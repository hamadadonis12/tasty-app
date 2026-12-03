<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Growth\DiscountCodes;
use App\Application\Realtime\EventBus;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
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
    /** Statuses that mean an order is still on its way. */
    private const ACTIVE = [
        OrderStatus::Placed,
        OrderStatus::Accepted,
        OrderStatus::Preparing,
        OrderStatus::Ready,
        OrderStatus::Dispatched,
        OrderStatus::PickedUp,
    ];

    public function __construct(
        private readonly CartValidator $cart,
        private readonly LoyaltyLedger $loyalty,
        private readonly EventBus $events,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function place(
        Customer $customer,
        Branch $branch,
        CustomerAddress $address,
        array $lines,
        string $idempotencyKey,
        int $loyaltyPointsToRedeem = 0,
        ?string $deliveryInstructions = null,
        ?int $clientSubtotalCentimes = null,
        ?int $clientTotalCentimes = null,
        ?string $discountCode = null,
    ): Order {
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

        return DB::transaction(function () use (
            $customer, $branch, $address, $lines, $idempotencyKey,
            $loyaltyPointsToRedeem, $deliveryInstructions, $clientSubtotalCentimes, $clientTotalCentimes, $discountCode
        ): Order {
            /*
             * The customer row is locked for the rest of the transaction.
             *
             * It serialises everything that is per-customer and racy at once:
             * the duplicate-order check, the one-active-order rule and the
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
             * One order on the way at a time.
             *
             * Checked here, under the customer lock, before anything is
             * priced. The app shows a single live order and tracks a single
             * driver, so a second concurrent order would have nowhere to
             * appear - and a customer who taps Confirm again because the first
             * order has not shown up yet should be told why, not given two.
             *
             * A product rule rather than a safety one: it is enforced in this
             * one place and can be relaxed without touching anything else.
             */
            $active = Order::where('customer_id', $customer->id)
                ->whereIn('status', array_map(fn (OrderStatus $s): string => $s->value, self::ACTIVE))
                ->first();

            if ($active !== null) {
                throw DomainException::of(ErrorCode::OrderAlreadyActive, [
                    'order_id' => $active->public_id,
                    'reference' => $active->reference,
                ]);
            }

            // Priced from the database, now, inside the transaction that will
            // write the order.
            $validated = $this->cart->validate(
                $branch->fresh(['restaurant']),
                $lines,
                (float) $address->lat,
                (float) $address->lng,
                $clientSubtotalCentimes,
                $clientTotalCentimes,
            );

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

            $discount = 0;
            $currency = Currency::from($validated['currency']);

            /*
             * A discount code first, then points against what is left
             * (audit G-127). The code's limits are checked again here, under
             * the customer lock, and its use is written with the order.
             */
            $codeQuote = $discountCode === null || trim($discountCode) === ''
                ? null
                : app(DiscountCodes::class)->quote($discountCode, $customer, $branch, Money::of($validated['subtotal_centimes'], $currency), lock: true);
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

                $discount = min(
                    $this->loyalty->valueIn($loyaltyPointsToRedeem, $currency),
                    $validated['subtotal_centimes'] - $codeDiscount,
                );

                // Only the points the discount actually used are spent. When
                // the discount is capped at the food total, asking for more
                // points used to take all of them (audit G-142).
                $loyaltyPointsToRedeem = $this->loyalty->pointsWorth($discount, $currency);
                $discount = $this->loyalty->valueIn($loyaltyPointsToRedeem, $currency);
            }

            $discount += $codeDiscount;
            $total = max(0, $validated['total_centimes'] - $discount);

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
                    'customer_address_id' => $address->id,
                    'idempotency_key' => $idempotencyKey,
                    'status' => OrderStatus::Placed,

                    /*
                     * Copied, not joined.
                     *
                     * A branch renamed next month, a restaurant that changes
                     * hands, an address the customer edits - none of them may
                     * rewrite what this order was.
                     */
                    'restaurant_name' => $branch->restaurant->name,
                    'branch_name' => $branch->name,
                    'address_snapshot' => $this->snapshotAddress($address, $deliveryInstructions),

                    'subtotal_centimes' => $validated['subtotal_centimes'],
                    'delivery_fee_centimes' => $validated['delivery_fee_centimes'],
                    'loyalty_points_redeemed' => $loyaltyPointsToRedeem,
                    'discount_centimes' => $discount,
                    'code_discount_centimes' => $codeDiscount,
                    'discount_code_id' => $codeQuote['code_id'] ?? null,
                    'total_centimes' => $total,
                    'allowed_vehicle_types' => ['moto', 'car'],
                    'placed_at' => now(),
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

            $this->decrementStock($branch, $validated['lines']);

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
                'to_status' => OrderStatus::Placed->value,
                'actor_type' => 'customer',
                'actor_id' => $customer->id,
                'occurred_at' => now(),
            ]);

            if ($loyaltyPointsToRedeem > 0) {
                $this->loyalty->redeem($customer, $loyaltyPointsToRedeem, $order);
            }

            if ($codeQuote !== null && $codeDiscount > 0) {
                app(DiscountCodes::class)->redeem($codeQuote['code_id'], $customer, $order, $codeDiscount);
            }

            if ($deliveryInstructions !== null && $deliveryInstructions !== '') {
                $address->forceFill([
                    'instructions' => mb_substr($deliveryInstructions, 0, 500),
                ])->save();
            }

            $this->events->orderChanged($order, null, OrderStatus::Placed->value);

            return $order->load(['items.modifiers', 'branch.restaurant', 'address']);
        });
    }

    /**
     * Take the ordered quantities out of branch stock.
     *
     * One conditional statement per line: the row is only decremented if it
     * still holds enough, so the check and the write cannot come apart. Two
     * customers racing for the last portion produce one success and one
     * refusal, and the refusal rolls back the order with it - never a
     * half-placed order for stock that was not there.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function decrementStock(Branch $branch, array $lines): void
    {
        $short = [];

        // A combo takes stock from each counted dish in it (audit G-125).
        $units = [];
        foreach ($lines as $line) {
            foreach ($line['_stock'] ?? [] as $part) {
                $units[] = ['_model_id' => $part['menu_item_id'], 'quantity' => $part['quantity'], 'item_id' => $line['combo_id'] ?? null, 'name' => $line['name']];
            }

            if ($line['_tracks_stock'] === true) {
                $units[] = $line;
            }
        }

        foreach ($units as $line) {
            $quantity = (int) $line['quantity'];

            $updated = DB::table('branch_menu_items')
                ->where('branch_id', $branch->id)
                ->where('menu_item_id', $line['_model_id'])
                ->where('stock_count', '>=', $quantity)
                ->update([
                    'stock_count' => DB::raw('stock_count - '.$quantity),
                    'updated_at' => now(),
                ]);

            /*
             * The one stock change a guest's menu shows: the last one sold.
             *
             * A query-builder update fires no model event, so the cached menu
             * would keep offering it for up to five minutes. Order placement
             * would still refuse the order, but the customer should not be
             * shown something that is gone. Only a sell-out invalidates -
             * bumping on every sale would empty every cached menu on every
             * order during a rush.
             */
            if ($updated > 0) {
                $soldOut = DB::table('branch_menu_items')
                    ->where('branch_id', $branch->id)
                    ->where('menu_item_id', $line['_model_id'])
                    ->where('stock_count', '<=', 0)
                    ->exists();

                if ($soldOut) {
                    DB::afterCommit(fn () => app(CatalogueCache::class)->bump());
                }
            }

            if ($updated === 0) {
                $short[] = [
                    'item_id' => $line['item_id'],
                    'name' => $line['name'],
                    'requested' => $quantity,
                    'available' => (int) (DB::table('branch_menu_items')
                        ->where('branch_id', $branch->id)
                        ->where('menu_item_id', $line['_model_id'])
                        ->value('stock_count') ?? 0),
                ];
            }
        }

        if ($short !== []) {
            throw DomainException::of(ErrorCode::ItemUnavailable, [
                'hint' => 'stock_changed',
                'items' => $short,
            ], __('Someone else took the last of something in your order.'));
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

    private function existingFor(Customer $customer, string $key): ?Order
    {
        return Order::where('customer_id', $customer->id)
            ->where('idempotency_key', $key)
            ->first()
            ?->load(['items.modifiers', 'branch.restaurant', 'address']);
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
