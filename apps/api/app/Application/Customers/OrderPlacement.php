<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Events\DomainEvents;
use App\Application\Growth\DiscountCodes;
use App\Application\Growth\PlusBenefits;
use App\Application\Growth\RewardVouchers;
use App\Application\Menus\BranchStock;
use App\Application\Orders\ActiveOrderLimit;
use App\Application\Orders\DeliveryWaivers;
use App\Application\Orders\OrderPayments;
use App\Application\Orders\OrderScheduling;
use App\Application\Orders\OrderTips;
use App\Application\Promotions\OfferPricing;
use App\Application\Realtime\EventBus;
use App\Application\Risk\RiskRules;
use App\Domain\Orders\OrderPaymentMethod;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\H3Index;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Events\WalletPaymentRequested;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Turning a cart into an order.
 *
 * Everything that decides what the customer is charged happens inside one
 * transaction: coverage, opening hours, availability, stock, prices, the
 * delivery fee and the points spent. The cart-validation endpoint runs the
 * same checks a moment earlier, but its answer is advisory - it is already
 * stale by the time the app renders it, and it travelled through a device
 * somebody else controls. Nothing it returned is trusted here.
 *
 * Idempotent by construction: the customer's key is stored on the order under
 * a partial unique index, so a double tap, a retried request and an app that
 * reconnected all resolve to the same order rather than to three.
 */
final class OrderPlacement
{
    public function __construct(
        private readonly CartValidator $cart,
        private readonly LoyaltyLedger $loyalty,
        private readonly EventBus $events,
        private readonly QuoteBook $quotes,
        private readonly RiskRules $risk,
        private readonly DomainEvents $domainEvents,
        private readonly BranchStock $stock,
        private readonly OrderScheduling $scheduling,
        private readonly OrderTips $tips,
        private readonly H3Index $h3,
        private readonly ActiveOrderLimit $activeLimit,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function place(
        Customer $customer,
        Branch $branch,
        ?CustomerAddress $address,
        array $lines,
        string $idempotencyKey,
        int $loyaltyPointsToRedeem = 0,
        ?string $deliveryInstructions = null,
        ?int $clientSubtotalCentimes = null,
        ?int $clientTotalCentimes = null,
        string $fulfilment = CartValidator::DELIVERY,
        ?string $quoteId = null,
        ?string $discountCode = null,
        OrderPaymentMethod $paymentMethod = OrderPaymentMethod::Cash,
        ?int $clientPayableCentimes = null,
        ?CarbonImmutable $scheduledFor = null,
        int $tipCentimes = 0,
        bool $leaveAtDoor = false,
        int $walletCentimes = 0,
    ): Order {
        $pickup = $fulfilment === CartValidator::PICKUP;

        // A delivery needs somewhere to go; a pickup needs nowhere.
        if (! $pickup && $address === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'address_id' => [__('Choose a delivery address.')],
            ]);
        }

        /*
         * An existing order for this key ends the request here.
         *
         * Returned rather than refused: the caller asked for something that
         * has already happened, and the honest answer is the order itself.
         */
        $existing = $this->existingFor($customer, $idempotencyKey);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->placeOnce(
                $customer, $branch, $pickup ? null : $address, $lines, $idempotencyKey, $loyaltyPointsToRedeem,
                $deliveryInstructions, $clientSubtotalCentimes, $clientTotalCentimes, $pickup ? CartValidator::PICKUP : CartValidator::DELIVERY, $quoteId,
                $discountCode, $paymentMethod, $clientPayableCentimes,
                $scheduledFor, max(0, $tipCentimes), $leaveAtDoor, max(0, $walletCentimes),
            );
        } catch (DomainException $e) {
            /*
             * A quote that no longer holds comes back with a new one.
             *
             * Issued after the failed transaction has rolled back, so the new
             * quote is kept: the app shows the new total and the customer
             * confirms it in one more tap rather than starting checkout over.
             */
            if ($quoteId !== null && in_array($e->errorCode, [ErrorCode::QuoteExpired, ErrorCode::MenuChanged], true)) {
                throw DomainException::of($e->errorCode, $e->details + [
                    'quote' => $this->freshQuote($customer, $branch, $address, $lines, $pickup, $scheduledFor),
                ], $e->getMessage());
            }

            throw $e;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function placeOnce(
        Customer $customer,
        Branch $branch,
        ?CustomerAddress $address,
        array $lines,
        string $idempotencyKey,
        int $loyaltyPointsToRedeem,
        ?string $deliveryInstructions,
        ?int $clientSubtotalCentimes,
        ?int $clientTotalCentimes,
        string $fulfilment,
        ?string $quoteId,
        ?string $discountCode,
        OrderPaymentMethod $paymentMethod,
        ?int $clientPayableCentimes,
        ?CarbonImmutable $scheduledFor,
        int $tipCentimes,
        bool $leaveAtDoor,
        int $walletCentimes,
    ): Order {
        $pickup = $fulfilment === CartValidator::PICKUP;

        return DB::transaction(function () use (
            $customer, $branch, $address, $lines, $idempotencyKey,
            $loyaltyPointsToRedeem, $deliveryInstructions, $clientSubtotalCentimes, $clientTotalCentimes,
            $fulfilment, $pickup, $quoteId, $discountCode, $paymentMethod, $clientPayableCentimes,
            $scheduledFor, $tipCentimes, $leaveAtDoor, $walletCentimes
        ): Order {
            /*
             * The customer row is locked for the rest of the transaction.
             *
             * It serialises everything that is per-customer and racy at once:
             * the duplicate-order check, the active-order cap and the
             * points balance. Two checkouts from the same account queue behind
             * each other; two different customers never touch.
             */
            DB::table('customers')->where('id', $customer->id)->lockForUpdate()->first();

            // Re-read under the lock: a concurrent request may have committed
            // this key between the check above and this point.
            $existing = $this->existingFor($customer, $idempotencyKey);

            if ($existing !== null) {
                return $existing;
            }

            /*
             * A few orders on the way at once, like other delivery apps
             * (customer app HungerStation pass): the cap is
             * orders.max_active_per_customer (3 by default). Checked here,
             * under the customer lock, before anything is priced, so two
             * checkouts at the same moment cannot both pass the count. A
             * repeated Confirm is not a second order: the idempotency key
             * above already returned the first one.
             *
             * An order for later (G-124) is not "on the way" yet: it does
             * not count, and is not blocked by orders on the way. A customer
             * may have a few waiting at once.
             */
            if ($scheduledFor === null) {
                $this->activeLimit->assertRoom($customer);
            } else {
                $waiting = Order::where('customer_id', $customer->id)->where('status', OrderStatus::Scheduled->value)->count();
                $limit = max(1, (int) config('orders.scheduling.max_waiting_per_customer', 3));

                if ($waiting >= $limit) {
                    throw DomainException::of(ErrorCode::SlotUnavailable, ['reason' => 'too_many_waiting', 'limit' => $limit],
                        trans_choice('You can have :count order for later at a time.|You can have :count orders for later at a time.', $limit));
                }
            }

            /*
             * The slot (G-124), checked inside the transaction against the
             * hours, closures and preparation time as they are now. The
             * cart is then checked for the moment the kitchen gets it.
             */
            $travelMinutes = null;
            $kitchenAt = null;

            if ($scheduledFor !== null) {
                $travelMinutes = $this->scheduling->travelMinutes($branch, $this->dropoffCell($address), $pickup);
                $scheduledFor = $this->scheduling->assertBookable($branch, $scheduledFor, $travelMinutes, lockSlot: true, channel: $fulfilment);
                $kitchenAt = $scheduledFor->subMinutes($branch->effectivePreparationMinutes() + $travelMinutes);
            }

            // Priced from the database, now, inside the transaction that will
            // write the order. With a quote, the total is compared with the
            // quote below rather than with today's fee rules.
            $validated = $this->cart->validate(
                $branch->fresh(['restaurant']),
                $lines,
                $address === null ? null : (float) $address->lat,
                $address === null ? null : (float) $address->lng,
                $clientSubtotalCentimes,
                $quoteId === null ? $clientTotalCentimes : null,
                $fulfilment,
                $kitchenAt,
            );

            /*
             * Francs only, until currency rules exist (tracker RM-22). The
             * providers, settlements and the loyalty ledger all count in
             * francs; an order in other money is refused by name rather than
             * taken and settled as if it were francs.
             */
            if (! in_array($validated['currency'], (array) config('orders.accepted_currencies', ['CDF']), true)) {
                throw DomainException::of(ErrorCode::CurrencyNotAccepted, [
                    'currency' => $validated['currency'],
                    'accepted' => array_values((array) config('orders.accepted_currencies', ['CDF'])),
                ]);
            }

            $quote = $quoteId === null
                ? null
                : $this->quotes->claimable($quoteId, $customer, $branch, $lines, $fulfilment, $validated['dropoff_cell']);

            /*
             * Changes block placement.
             *
             * A price that moved or an item that sold out has to be seen and
             * accepted before the customer is charged. Placing anyway and
             * telling them afterwards is how an app loses someone in one
             * order.
             */
            if (! $validated['orderable']) {
                throw DomainException::of(
                    $this->codeForChanges($validated['changes']),
                    [
                        'changes' => $validated['changes'],
                        'hint' => 'confirm_changes',
                        'subtotal_centimes' => $validated['subtotal_centimes'],
                        'delivery_fee_centimes' => $validated['delivery_fee_centimes'],
                        'total_centimes' => $validated['total_centimes'],
                    ],
                    __('Some items changed. Please review your order before confirming.'),
                );
            }

            /*
             * The locked quote (audit G-119).
             *
             * Within its time, the customer pays exactly what it said - the
             * fees and tax it was priced with, even if an administrator has
             * changed a rule since. A price or option the restaurant changed
             * is not ours to hold, so that refuses with the reason; so does a
             * quote that has run out.
             */
            if ($quote !== null) {
                if ($quote->isExpired()) {
                    throw DomainException::of(ErrorCode::QuoteExpired, ['hint' => 'quote_expired']);
                }

                if ($quote->menu_hash !== $validated['menu_hash']) {
                    throw DomainException::of(ErrorCode::MenuChanged, [
                        'hint' => 'menu_changed',
                        'changes' => [[
                            'type' => 'price_changed',
                            'item' => __('Order total'),
                            'detail' => __('The restaurant changed a price or an option since you were shown this total.'),
                        ]],
                    ]);
                }

                // Priced in other money than the menu is now (audit G-40):
                // the quote cannot be honoured.
                if (($quote->pricing['currency'] ?? 'CDF') !== $validated['currency']) {
                    throw DomainException::of(ErrorCode::MenuChanged, [
                        'hint' => 'menu_changed',
                        'changes' => [[
                            'type' => 'price_changed',
                            'item' => __('Order total'),
                            'detail' => __('The restaurant changed a price or an option since you were shown this total.'),
                        ]],
                    ]);
                }

                // A quote issued before the busy-time fee existed held none,
                // so none is charged with it (tracker G-124).
                $validated = array_merge($validated, [
                    'busy_fee_centimes' => 0,
                    'busy_fee_driver_share_centimes' => 0,
                    'busy_fee_rule_id' => null,
                ], $quote->pricing);

                if ($clientTotalCentimes !== null && $clientTotalCentimes !== $quote->total_centimes) {
                    throw DomainException::of(ErrorCode::PriceChanged, [
                        'hint' => 'confirm_changes',
                        'total_centimes' => $quote->total_centimes,
                    ], __('The total has changed since you last saw it.'));
                }
            }

            $discount = 0;
            $currency = Currency::from($validated['currency']);

            /*
             * A discount code first, then points against what is left
             * (audit G-127). The code's limits are checked again here, under
             * the customer lock, and its use is written with the order.
             */
            /*
             * The restaurant's own offer first (restaurant portal, "Offers"):
             * the best one for this basket, its limits checked again under a
             * lock on the offer. The restaurant pays for it. The code and
             * points below count from what is left of the food.
             */
            $offer = app(OfferPricing::class)->best($branch, $validated['lines'], (int) $validated['subtotal_centimes'],
                (int) $validated['delivery_fee_centimes'], $pickup, $currency->value, (int) $customer->id, lock: true);
            $offerFood = (int) ($offer['food_minor'] ?? 0);
            $offerDiscount = (int) ($offer['amount_minor'] ?? 0);

            $codeQuote = $discountCode === null || trim($discountCode) === ''
                ? null
                : app(DiscountCodes::class)->quote($discountCode, $customer, $branch, Money::of($validated['subtotal_centimes'] - $offerFood, $currency), lock: true);
            $codeDiscount = $codeQuote['amount_minor'] ?? 0;

            if ($loyaltyPointsToRedeem > 0) {
                // Checked before the order exists so an unaffordable spend
                // creates nothing at all. The binding check is inside
                // redeem(), under the same lock.
                $balance = $this->loyalty->balanceFor($customer);

                if ($loyaltyPointsToRedeem > $balance) {
                    throw DomainException::of(ErrorCode::InsufficientLoyaltyPoints, [
                        'points' => [trans_choice('You have :count point available.|You have :count points available.', $balance)],
                        'available_points' => $balance,
                    ]);
                }

                // Only the points the discount actually used are spent, the
                // same sum checkout showed (audit G-142, tracker CA-14).
                $points = $this->loyalty->discountFor($loyaltyPointsToRedeem, $validated['subtotal_centimes'] - $offerFood - $codeDiscount, $currency);
                $loyaltyPointsToRedeem = $points['points'];
                $discount = $points['discount_minor'];
            }

            /*
             * TastyLife Plus free delivery, then a voucher bought with points,
             * on what is left of the fees after the restaurant's offer
             * (TastyLife Plus package). Paid by TastyLife: part of the
             * discount, never taken from the restaurant's statement. Worked
             * out as checkout showed it (DeliveryWaivers), the voucher
             * locked so two orders cannot use it.
             */
            $waivers = app(DeliveryWaivers::class)->quote($customer, $branch, $validated, $offer, lock: true);
            $plusDiscount = $waivers['plus']['applies'] ? $waivers['plus']['amount_minor'] : 0;
            $voucherDiscount = $waivers['voucher_minor'];

            $discount += $codeDiscount + $offerDiscount + $plusDiscount + $voucherDiscount;
            $total = max(0, $validated['total_centimes'] - $discount);

            /*
             * The driver's tip, chosen at checkout (tracker #54). Not part of
             * the order total: it is paid with it, and is all the driver's.
             */
            $this->tips->assertCheckoutTip($currency->value, $tipCentimes, $pickup);
            $payable = $total + $tipCentimes;

            /*
             * The part paid from the wallet (docs/ops/wallet.md): never more
             * than there is to pay. The wallet itself takes it below, in this
             * transaction, and refuses if the money is not there.
             */
            if ($walletCentimes > $payable) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'wallet_centimes' => [__('You cannot use more from your wallet than there is to pay.')],
                ]);
            }
            $rest = $payable - $walletCentimes;

            /*
             * Left at the door (feature #41): only an order with nothing
             * left to pay can be, because cash has to be handed over.
             */
            if ($leaveAtDoor && ($pickup || (! $paymentMethod->isPrepaid() && $rest > 0))) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'leave_at_door' => [__('An order can be left at the door only when it is paid online.')],
                ]);
            }

            /*
             * What the customer was shown to pay, after their code and
             * points (tracker RM-22). Optional, so older app versions keep
             * working; when sent, any other amount is refused before
             * anything is written, with the amount the server would charge.
             */
            if ($clientPayableCentimes !== null && $clientPayableCentimes !== $payable) {
                throw DomainException::of(ErrorCode::PriceChanged, [
                    'hint' => 'confirm_changes',
                    'total_centimes' => $validated['total_centimes'],
                    'discount_centimes' => $discount,
                    'loyalty_points' => $loyaltyPointsToRedeem,
                    'tip_centimes' => $tipCentimes,
                    'payable_centimes' => $payable,
                ], __('The amount to pay has changed since you last saw it. Check the new total before confirming.'));
            }

            /*
             * Paid up front by mobile money: held until the provider confirms
             * the money (tracker RM-21). Nothing to pay - points or a code
             * covered everything - is paid already.
             */
            $held = $paymentMethod->isPrepaid() && $rest > 0;

            try {
                // A savepoint, so a duplicate-key failure does not abort the
                // transaction this runs inside - the recovery read below has
                // to be able to run on the same connection.
                $order = DB::transaction(fn (): Order => Order::create([
                    'branch_id' => $branch->id,
                    // Fixed with the order: a restaurant that later changes
                    // the currency it prices in cannot relabel this one.
                    'currency' => $currency->value,
                    'customer_id' => $customer->id,
                    'customer_address_id' => $address?->id,
                    'idempotency_key' => $idempotencyKey,
                    'status' => $scheduledFor === null ? OrderStatus::Placed : OrderStatus::Scheduled,
                    // For later (G-124): the slot, and the travel estimate the
                    // release time is planned with.
                    'scheduled_for' => $scheduledFor,
                    'scheduled_travel_minutes' => $travelMinutes,
                    // The driver's tip (#54) and the drop-off wish (#41).
                    'tip_centimes' => $tipCentimes,
                    'tip_source' => $tipCentimes > 0 ? OrderTips::CHECKOUT : null,
                    'tip_added_at' => $tipCentimes > 0 ? now() : null,
                    'leave_at_door' => $leaveAtDoor,
                    'fulfilment' => $fulfilment,
                    'quote_id' => $quote?->public_id,

                    /*
                     * Copied, not joined.
                     *
                     * A branch renamed next month, a restaurant that changes
                     * hands, an address the customer edits - none of them may
                     * rewrite what this order was.
                     */
                    'restaurant_name' => $branch->restaurant->name,
                    'branch_name' => $branch->name,
                    'address_snapshot' => $address === null ? null : $this->snapshotAddress($address, $deliveryInstructions),

                    'subtotal_centimes' => $validated['subtotal_centimes'],
                    'delivery_fee_centimes' => $validated['delivery_fee_centimes'],
                    'small_order_fee_centimes' => $validated['small_order_fee_centimes'],
                    // The busy-time fee and the driver's part of it (G-124).
                    'busy_fee_centimes' => (int) $validated['busy_fee_centimes'],
                    'busy_fee_driver_share_centimes' => (int) $validated['busy_fee_driver_share_centimes'],
                    'busy_fee_rule_id' => $validated['busy_fee_rule_id'],
                    // Kept with the order, so a rate changed next month
                    // cannot rewrite this receipt (audit G-115).
                    'tax_centimes' => (int) $validated['tax']['tax_centimes'],
                    'tax_rate_basis_points' => $validated['tax']['rate_basis_points'],
                    'tax_inclusive' => (bool) $validated['tax']['inclusive'],
                    'tax_label' => $validated['tax']['label'],
                    'loyalty_points_redeemed' => $loyaltyPointsToRedeem,
                    'discount_centimes' => $discount,
                    'code_discount_centimes' => $codeDiscount,
                    'discount_code_id' => $codeQuote['code_id'] ?? null,
                    // The restaurant's offer: part of discount_centimes, and
                    // what it gave, kept with the order.
                    'offer_id' => $offer['offer_id'] ?? null,
                    'offer_discount_centimes' => $offerDiscount,
                    'offer_terms' => $offer['terms'] ?? null,
                    // TastyLife Plus and a points voucher: part of
                    // discount_centimes, paid by TastyLife.
                    'plus_discount_centimes' => $plusDiscount,
                    'voucher_discount_centimes' => $voucherDiscount,
                    'total_centimes' => $total,
                    'allowed_vehicle_types' => $pickup ? [] : ['moto', 'car'],
                    'placed_at' => now(),
                    'payment_method' => $paymentMethod->value,
                    'payment_due_at' => $held ? OrderPayments::dueAt() : null,
                    'paid_at' => ($paymentMethod->isPrepaid() || ($walletCentimes > 0 && $rest === 0)) && ! $held ? now() : null,
                    'wallet_paid_centimes' => $walletCentimes,
                ]));
            } catch (QueryException $e) {
                /*
                 * Two requests arrived at once and the other won the insert.
                 *
                 * The index did its job; return the order that exists rather
                 * than failing a request that asked for something already
                 * true.
                 */
                if (($e->errorInfo[0] ?? null) === '23505') {
                    return $this->existingFor($customer, $idempotencyKey)
                        ?? throw $e;
                }

                throw $e;
            }

            foreach ($validated['lines'] as $line) {
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'menu_item_id' => $line['_model_id'],
                    'name' => $line['name'],
                    'unit_price_centimes' => $line['unit_price_centimes'],
                    'quantity' => $line['quantity'],
                    'line_total_centimes' => $line['line_total_centimes'],
                    'notes' => $line['notes'],
                    'menu_combo_id' => $line['_combo_model_id'] ?? null,
                    'components' => $line['_components'] ?? null,
                ]);

                foreach ($line['_modifier_models'] as $modifier) {
                    OrderItemModifier::create([
                        'order_item_id' => $orderItem->id,
                        'menu_item_modifier_id' => $modifier->id,
                        'name' => $modifier->name,
                        'price_delta_centimes' => $modifier->price_delta_centimes,
                    ]);
                }
            }

            // The menu module's stock, through the menu module (audit NF-055).
            /*
             * Through the menu module (audit NF-055). A null stock_count means
             * the branch does not count that item, not that it has none; a
             * combo takes stock from each counted dish in it (audit G-125).
             */
            $units = [];
            foreach ($validated['lines'] as $line) {
                foreach ($line['_stock'] ?? [] as $part) {
                    $units[] = [
                        'menu_item_id' => (int) $part['menu_item_id'],
                        'item_id' => (string) ($line['combo_id'] ?? $line['item_id'] ?? ''),
                        'name' => (string) $line['name'],
                        'quantity' => (int) $part['quantity'],
                    ];
                }

                if (($line['_tracks_stock'] ?? false) === true) {
                    $units[] = [
                        'menu_item_id' => (int) $line['_model_id'],
                        'item_id' => (string) $line['item_id'],
                        'name' => (string) $line['name'],
                        'quantity' => (int) $line['quantity'],
                    ];
                }
            }
            $this->stock->take((int) $branch->id, $units);

            /*
             * The order's first history row, written in the same transaction.
             *
             * A retry never reaches here - it returns the existing order above
             * - so the kitchen sees one new order, not one per retry, and the
             * history cannot disagree with the order that exists.
             */
            OrderEvent::create([
                'order_id' => $order->id,
                'from_status' => null,
                'to_status' => $order->status->value,
                'actor_type' => 'customer',
                'actor_id' => $customer->id,
                // The login behind the customer (audit NF-056).
                'actor_user_id' => $customer->user_id,
                'occurred_at' => now(),
            ]);

            // The wallet takes its part now, or refuses and the order is
            // rolled back with it (Payments, WalletFollowsOrder).
            if ($walletCentimes > 0) {
                event(new WalletPaymentRequested((int) $order->id, (int) $customer->id, $customer->user_id === null ? null : (int) $customer->user_id, $walletCentimes, $currency->value));
            }

            if ($loyaltyPointsToRedeem > 0) {
                $this->loyalty->redeem($customer, $loyaltyPointsToRedeem, $order);
            }

            if ($offer !== null && $offerDiscount > 0) {
                app(OfferPricing::class)->redeem($offer['offer_id'], (int) $order->id, (int) $customer->id, $offerDiscount, $currency->value);
            }

            if ($codeQuote !== null && $codeDiscount > 0) {
                app(DiscountCodes::class)->redeem($codeQuote['code_id'], $customer, $order, $codeDiscount);
            }

            // The month's free deliveries are counted again under the
            // customer lock; a race lost to another order is a changed price.
            if ($plusDiscount > 0 && ! app(PlusBenefits::class)->recordUse((int) $waivers['plus']['subscription_id'], (int) $customer->id, (int) $order->id, $plusDiscount, $currency->value)) {
                throw DomainException::of(ErrorCode::PriceChanged, ['hint' => 'confirm_changes'],
                    __('The amount to pay has changed since you last saw it. Check the new total before confirming.'));
            }

            if ($waivers['voucher'] !== null && $voucherDiscount > 0) {
                app(RewardVouchers::class)->use($waivers['voucher'], (int) $order->id, $voucherDiscount, $currency->value);
            }

            /*
             * Instructions typed at checkout belong to this order only.
             *
             * They used to be written over the saved address too, so "leave
             * it with the guard tonight" became the standing instruction for
             * every later order (audit G-174). The order keeps them in its
             * address snapshot; the saved address is changed in the address
             * book, by the customer.
             */

            if ($quote !== null) {
                $this->quotes->markUsed($quote, $order->id, $customer->id);
            }

            // Fraud and risk rules (audit G-118): flags for an administrator,
            // and a hold before dispatch when that is switched on.
            $this->risk->orderPlaced($order, $customer);

            // A held order is announced to the customer only; the
            // restaurant hears of it when it is paid (tracker RM-21).
            // An order for later is announced as scheduled: the restaurant
            // sees it among its upcoming orders, not as one to start (G-124).
            $this->events->orderChanged($order, null, $order->status->value);

            // For other systems, in the same transaction (audit G-87).
            $this->domainEvents->orderPlaced($order);

            return $order->load(['items.modifiers', 'branch.restaurant', 'address']);
        });
    }

    /** The drop-off's H3 cell, for the travel estimate; null for a pickup. */
    private function dropoffCell(?CustomerAddress $address): ?string
    {
        if ($address === null) {
            return null;
        }

        try {
            return $this->h3->latLngToCell((float) $address->lat, (float) $address->lng, (int) config('dispatch.h3.resolution'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $changes
     */
    private function codeForChanges(array $changes): ErrorCode
    {
        $types = array_column($changes, 'type');

        $modifierProblems = [
            'modifier_unknown',
            'modifier_duplicated',
            'modifier_required',
            'modifier_below_minimum',
            'modifier_above_maximum',
        ];

        return match (true) {
            in_array('branch_closed', $types, true) => ErrorCode::BranchClosed,
            in_array('price_changed', $types, true) => ErrorCode::PriceChanged,
            array_intersect($modifierProblems, $types) !== [] => ErrorCode::ModifierSelectionInvalid,
            default => ErrorCode::ItemUnavailable,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotAddress(CustomerAddress $address, ?string $instructions): array
    {
        return [
            'address' => $address->address,
            'commune' => $address->commune,
            'neighbourhood' => $address->neighbourhood,
            'building' => $address->building,
            'unit' => $address->unit,
            'floor' => $address->floor,
            'landmark' => $address->landmark,
            'instructions' => $instructions !== null && $instructions !== ''
                ? mb_substr($instructions, 0, 500)
                : $address->instructions,
            'lat' => (float) $address->lat,
            'lng' => (float) $address->lng,
        ];
    }

    /**
     * The order this key already placed, inside the idempotency window.
     *
     * Within config('orders.idempotency_window_minutes') a repeated key is a
     * retry and gets the same order back. After it, the key is not a retry of
     * anything a person is still waiting on: it is refused rather than
     * quietly returning an order from last week as if it were new (audit
     * G-174 - the setting existed but nothing read it).
     */
    private function existingFor(Customer $customer, string $key): ?Order
    {
        $order = Order::where('customer_id', $customer->id)
            ->where('idempotency_key', $key)
            ->first();

        if ($order === null) {
            return null;
        }

        $window = max(1, (int) config('orders.idempotency_window_minutes'));

        if ($order->created_at !== null && $order->created_at->lt(now()->subMinutes($window))) {
            throw DomainException::of(ErrorCode::IdempotencyKeyReused, [
                'hint' => 'key_expired',
                'order_id' => $order->public_id,
            ]);
        }

        return $order->load(['items.modifiers', 'branch.restaurant', 'address']);
    }

    /**
     * A new quote for the same basket, for a refusal to carry.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<string, mixed>|null
     */
    private function freshQuote(Customer $customer, Branch $branch, ?CustomerAddress $address, array $lines, bool $pickup, ?CarbonImmutable $scheduledFor = null): ?array
    {
        try {
            /*
             * An order for later is priced for when the kitchen would get it
             * (G-124), as at placement: priced "now", a breakfast booked at
             * night would come back as closed or unavailable.
             */
            $kitchenAt = null;
            if ($scheduledFor !== null) {
                $travel = $this->scheduling->travelMinutes($branch, $this->dropoffCell($address), $pickup);
                $slot = $this->scheduling->assertBookable($branch, $scheduledFor, $travel, channel: $pickup ? CartValidator::PICKUP : CartValidator::DELIVERY);
                $kitchenAt = $slot->subMinutes($branch->effectivePreparationMinutes() + $travel);
            }

            $validated = $this->cart->validate(
                $branch->fresh(['restaurant']),
                $lines,
                $address === null ? null : (float) $address->lat,
                $address === null ? null : (float) $address->lng,
                fulfilment: $pickup ? CartValidator::PICKUP : CartValidator::DELIVERY,
                kitchenAt: $kitchenAt,
            );
        } catch (DomainException) {
            // The basket cannot be priced at all now; the refusal says why
            // on its own and the app sends the customer back to the cart.
            return null;
        }

        $quote = $this->quotes->issue($customer, $branch, $lines, $validated);

        return $quote === null ? null : [
            'id' => $quote->public_id,
            'expires_at' => $quote->expires_at->toIso8601String(),
            ...QuoteBook::pricingOf($validated),
        ];
    }

    /**
     * Award points for an order the backend has confirmed delivered.
     *
     * Called from the delivery completion path, never from checkout: an order
     * that is cancelled after payment should not have earned anything, and
     * awarding at placement would mean clawing points back from someone who
     * did nothing wrong.
     */
    public function awardLoyaltyForDelivered(Order $order): void
    {
        if ($order->status !== OrderStatus::Delivered) {
            return;
        }

        $this->loyalty->earnForDelivered($order);
    }
}
