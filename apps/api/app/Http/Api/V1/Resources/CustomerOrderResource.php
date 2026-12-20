<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Cities\CityDirectory;
use App\Application\Customers\LoyaltyLedger;
use App\Application\Deliveries\DeliveryChat;
use App\Application\Deliveries\FailedDeliveries;
use App\Application\Orders\LateCancellation;
use App\Application\Orders\OrderTips;
use App\Application\Promotions\OfferPricing;
use App\Application\Restaurants\RestaurantImages;
use App\Domain\Drivers\DriverCards;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\DriverCallWindow;
use App\Domain\Orders\OrderArrival;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\PhoneMasker;
use App\Models\Delivery;
use App\Models\DeliveryFailure;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Restaurant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An order as the customer who placed it sees it.
 *
 * Built as an allow-list, so a column added to orders later cannot appear here
 * by accident. Absent by construction: the handover code and its hash, the
 * driver's real phone number and identity documents, internal row ids,
 * dispatch scoring, payouts and anything belonging to another account.
 *
 * Money and names are read from the order's own snapshot rather than from the
 * live menu, branch or address rows, so a receipt says what it said the day it
 * was issued.
 */
final class CustomerOrderResource
{
    /** The short form, for a history list. */
    public static function summary(Order $order): array
    {
        return [
            'id' => $order->public_id,
            'reference' => $order->reference,
            'status' => $order->status->value,
            'restaurant' => $order->restaurant_name ?? $order->branch?->restaurant?->name,
            'branch' => $order->branch_name ?? $order->branch?->name,
            // For "Order again" (audit CA-23): which branch, and the main dish.
            'branch_id' => $order->getRelationValue('branch')?->getAttribute('public_id'),
            'first_item' => $order->getRelationValue('items')?->sortByDesc('quantity')->first()?->getAttribute('name'),
            'item_count' => $order->items->sum('quantity'),
            'total_centimes' => $order->total_centimes,

            'currency' => $order->currency ?? 'CDF',
            'placed_at' => $order->placed_at?->toIso8601String(),
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            // On its way. An order for later is not, until it is released.
            'is_active' => ! $order->status->isTerminal() && ! $order->isScheduled(),
            // Ordered for later (G-124): the slot chosen, and whether it is
            // still waiting to go to the restaurant. Free to cancel until then.
            'scheduled_for' => $order->getAttribute('scheduled_for')?->toIso8601String(),
            // The same slot on the restaurant's clock, as the time picker
            // showed it (QA TL-052): a phone set to another time zone must
            // not move 13:00 to 14:00.
            'scheduled_local' => self::scheduledLocal($order),
            'is_scheduled' => $order->isScheduled(),
            'released_at' => $order->getAttribute('released_at')?->toIso8601String(),
            'can_cancel' => in_array($order->status, [OrderStatus::Scheduled, OrderStatus::Placed], true),
            /*
             * A very late order (plan S4): when it was promised for, from
             * when the customer may cancel it for a full refund
             * (`available`), or - picked up already - be offered a support
             * case instead (`support_instead`), and how much comes back.
             * Null once accepted rules do not apply: before the restaurant
             * accepts (can_cancel covers it), finished, for later, pickup.
             */
            'late_cancel' => app(LateCancellation::class)->describe($order),
            // The driver's tip (tracker #54) and what the customer pays in
            // all: the order total and a tip chosen at checkout.
            'tip_centimes' => (int) ($order->getAttribute('tip_centimes') ?? 0),
            'amount_due_centimes' => OrderTips::amountDue($order),
            // Paid from the wallet at checkout, and what is left to pay by
            // mobile money or cash (docs/ops/wallet.md).
            'wallet_paid_centimes' => (int) ($order->getAttribute('wallet_paid_centimes') ?? 0),
            'left_to_pay_centimes' => OrderTips::leftToPay($order),
            // Collected at the counter, or delivered (audit G-131).
            'fulfilment' => $order->getAttribute('fulfilment') ?? 'delivery',
            // How it is paid (tracker CA-14). A mobile-money order waits for
            // its payment until payment_due_at; the restaurant sees it only
            // once it is paid (tracker RM-21).
            'payment_method' => $order->paymentMethod()->value,
            'awaiting_payment' => $order->isAwaitingPayment(),
            'payment_due_at' => $order->getAttribute('payment_due_at')?->toIso8601String(),
            'paid_at' => $order->getAttribute('paid_at')?->toIso8601String(),
            // Each status the order reached and when, oldest first, for the
            // tracking timeline (plan T2).
            'status_history' => self::statusHistory($order),
        ];
    }

    /**
     * Every status the order has been in and when it got there, oldest
     * first: [{status, at}], `status` an order status value and `at` an
     * ISO 8601 time.
     *
     * Read from the order's own history (order_events), which placement and
     * every transition write in the same transaction as the status, so it
     * cannot disagree with `status`. An order with no history rows (made
     * before they existed, or by hand) gets the steps its own timestamps
     * record.
     *
     * @return list<array{status: string, at: string}>
     */
    public static function statusHistory(Order $order): array
    {
        $events = $order->relationLoaded('events') ? $order->getRelation('events') : null;
        if (! $events instanceof Collection) {
            $events = OrderEvent::query()->where('order_id', $order->getKey())->get(['id', 'order_id', 'to_status', 'occurred_at']);
        }

        $history = [];
        foreach ($events->sortBy([['occurred_at', 'asc'], ['id', 'asc']]) as $event) {
            $at = $event->getAttribute('occurred_at');
            if ($at instanceof CarbonInterface) {
                $history[] = ['status' => (string) $event->getAttribute('to_status'), 'at' => $at->toIso8601String()];
            }
        }

        if ($history !== []) {
            return $history;
        }

        $steps = [
            [$order->isScheduled() || $order->getAttribute('scheduled_for') !== null ? OrderStatus::Scheduled : OrderStatus::Placed, $order->placed_at ?? $order->created_at],
            [OrderStatus::Placed, $order->getAttribute('released_at')],
            [OrderStatus::Accepted, $order->accepted_at],
            [OrderStatus::Ready, $order->ready_at],
            [OrderStatus::Delivered, $order->delivered_at],
            [OrderStatus::Cancelled, $order->cancelled_at],
        ];

        foreach ($steps as [$status, $at]) {
            if ($at instanceof CarbonInterface) {
                $history[] = ['status' => $status->value, 'at' => $at->toIso8601String()];
            }
        }

        usort($history, fn (array $a, array $b): int => strcmp($a['at'], $b['at']));

        return $history;
    }

    /**
     * A failed delivery, as the customer is told about it (audit G-131).
     *
     * @return array<string, mixed>|null
     */
    private static function deliveryFailure(Order $order): ?array
    {
        if ($order->getAttribute('delivery_failed_at') === null) {
            return null;
        }

        $failure = DeliveryFailure::query()->where('order_id', $order->getKey())->latest('id')->first();

        return $failure === null ? null : [
            'reason' => $failure->reason,
            'message' => FailedDeliveries::customerMessage($failure->reason),
            'reported_at' => $failure->reported_at->toIso8601String(),
            // open while operations decide; then the order is cancelled.
            'status' => $failure->status,
        ];
    }

    /**
     * The arrival window on the customer's order card: from the live
     * delivery's estimate, only while the order is on its way to an address.
     *
     * @return array{from: string, to: string, eta_at: string, status: 'on_time'|'late'}|null
     */
    public static function arrival(Order $order, ?CarbonInterface $now = null): ?array
    {
        if ($order->status->isTerminal() || $order->isScheduled()) {
            return null;
        }

        if (($order->getAttribute('fulfilment') ?? 'delivery') === 'pickup') {
            return null;
        }

        $delivery = $order->getRelationValue('delivery');
        $eta = $delivery instanceof Delivery ? $delivery->getAttribute('dropoff_eta_at') : null;
        // Before a driver is found: the kitchen's own prep time (close-out).
        $eta ??= self::kitchenArrival($order);

        return OrderArrival::window($eta instanceof CarbonInterface ? $eta : null, $now);
    }

    /**
     * Until when the customer may call the order's driver in the app
     * (docs/ops/in-app-calls.md), as an ISO 8601 time, by the rule the call
     * endpoint applies (DriverCallWindow). Null when there is nobody to
     * call: no driver yet, the driver was taken off the order, or calls are
     * switched off. While the driver is working the delivery it is the
     * earliest the window could close (now plus 30 minutes); after delivery
     * or cancellation, that moment plus 30 minutes, in the past once the
     * window has closed. The app shows its call-back row while it is ahead.
     */
    private static function callsAllowedUntil(Order $order): ?string
    {
        return app(DriverCallWindow::class)->customerMayCallUntil((int) $order->getKey())?->toIso8601String();
    }

    /** @return array<string, mixed>|null */
    private static function proofOfDelivery(Order $order): ?array
    {
        $delivered = Delivery::query()
            ->where('order_id', $order->getKey())
            ->where('left_at_door', true)
            ->latest('id')
            ->first();

        return $delivered === null ? null : DeliveryProofPresenter::make($delivered);
    }

    /** The full receipt. */
    public static function make(Order $order): array
    {
        // The menu's own ids, so "Reorder" can put the same dishes and options
        // back in the bag (TL-060). Null for a dish or option since removed.
        $itemIds = DB::table('menu_items')->whereIn('id', $order->items->pluck('menu_item_id')->filter()->all())->pluck('public_id', 'id');
        $comboIds = DB::table('menu_combos')->whereIn('id', $order->items->pluck('menu_combo_id')->filter()->all())->pluck('public_id', 'id');
        $modifierIds = DB::table('menu_item_modifiers')
            ->whereIn('id', $order->items->flatMap(fn ($item) => $item->modifiers->pluck('menu_item_modifier_id'))->filter()->all())
            ->pluck('public_id', 'id');

        return self::summary($order) + [
            'address' => $order->address_snapshot,

            'items' => $order->items->map(fn ($item): array => [
                // This line of this order, to say which line a problem is
                // about (package "After ordering"); not the menu's id.
                'line_id' => $item->getAttribute('public_id'),
                'item_id' => $itemIds[$item->getAttribute('menu_item_id')] ?? null,
                'combo_id' => $comboIds[$item->getAttribute('menu_combo_id')] ?? null,
                'name' => $item->name,
                'quantity' => $item->quantity,
                'unit_price_centimes' => $item->unit_price_centimes,
                'line_total_centimes' => $item->line_total_centimes,
                'notes' => $item->notes,
                // A combo's dishes, as they were when ordered (audit G-125).
                'components' => array_map(fn (array $c): array => [
                    'item_id' => $c['item_id'] ?? null, 'name' => $c['name'] ?? '', 'quantity' => (int) ($c['quantity'] ?? 1),
                ], is_array($item->getAttribute('components')) ? $item->getAttribute('components') : []),
                'modifiers' => $item->modifiers->map(fn ($modifier): array => [
                    'id' => $modifierIds[$modifier->getAttribute('menu_item_modifier_id')] ?? null,
                    'name' => $modifier->name,
                    'price_delta_centimes' => $modifier->price_delta_centimes,
                ])->values()->all(),
            ])->values()->all(),

            'totals' => [
                'subtotal_centimes' => $order->subtotal_centimes,
                'delivery_fee_centimes' => $order->delivery_fee_centimes,
                // Named so no client can present it as a road-distance fare.
                'delivery_fee_basis' => 'h3_grid_rings_demo_placeholder',
                'discount_centimes' => $order->discount_centimes ?? 0,
                // The discount-code part of the discount (audit G-127).
                'code_discount_centimes' => (int) ($order->code_discount_centimes ?? 0),
                // The restaurant's own offer (restaurant portal, "Offers"), part of discount_centimes.
                'offer_discount_centimes' => (int) ($order->getAttribute('offer_discount_centimes') ?? 0),
                'offer_label' => OfferPricing::headlineFor($order->getAttribute('offer_terms')),
                // TastyLife Plus free delivery and a free-delivery voucher
                // bought with points, parts of discount_centimes.
                'plus_discount_centimes' => (int) ($order->getAttribute('plus_discount_centimes') ?? 0),
                'voucher_discount_centimes' => (int) ($order->getAttribute('voucher_discount_centimes') ?? 0),
                'loyalty_points_redeemed' => $order->loyalty_points_redeemed ?? 0,
                // Fee rules and tax (audit G-115): shown on the receipt.
                'small_order_fee_centimes' => (int) ($order->getAttribute('small_order_fee_centimes') ?? 0),
                // The busy-time delivery fee (tracker G-124); 0 when none.
                'busy_fee_centimes' => (int) ($order->getAttribute('busy_fee_centimes') ?? 0),
                'tax' => OrderMoney::tax($order),
                // Taken off after ordering (audit G-131).
                'adjusted_centimes' => (int) ($order->getAttribute('adjusted_centimes') ?? 0),
                'total_centimes' => $order->total_centimes,
                // The driver's tip and what the customer hands over or pays
                // in all, so the order page, the receipt and checkout show
                // the same amount (QA TL-058).
                'tip_centimes' => (int) ($order->getAttribute('tip_centimes') ?? 0),
                'amount_due_centimes' => OrderTips::amountDue($order),

                'currency' => $order->currency ?? 'CDF',
            ],

            'adjustments' => OrderMoney::adjustments($order),
            // Money agreed back on a problem they reported, shown as a
            // refund line under the total (QA D8): how much, how it reaches
            // them (points, their mobile-money account, or support calls a
            // cash payer) and by when.
            'refunds' => OrderMoney::refunds($order),
            'delivery_failure' => self::deliveryFailure($order),

            // The on-time promise (design benchmark, Dec 2026): after
            // late_after, the customer gets `points` by themselves. on_time:
            // true or false once delivered, null before. credited: the points
            // were given. Null when no promise applies.
            'on_time' => app(LoyaltyLedger::class)->onTimePromise($order),

            /*
             * The tip (tracker #54): how it was given, and until when one
             * may still be added after delivery, with the choices offered.
             */
            'tip' => [
                'amount_centimes' => (int) ($order->getAttribute('tip_centimes') ?? 0),
                'source' => $order->getAttribute('tip_source'),
                'can_add_until' => OrderTips::canTipUntil($order)?->toIso8601String(),
                'options' => OrderTips::options((string) ($order->currency ?? 'CDF')),
            ],

            // Asked to be left at the door at checkout (feature #41), and the
            // photo the driver took when they did, shown to the customer only
            // for an order left at the door.
            'leave_at_door' => (bool) $order->getAttribute('leave_at_door'),
            'proof_of_delivery' => self::proofOfDelivery($order),

            /*
             * The arrival window from the delivery's own estimate
             * ("11:45 - 12:00") and whether it is still on time; null until
             * a delivery has an estimate, for a pickup, and once it is over.
             */
            'arrival' => self::arrival($order),
            'calls_allowed_until' => self::callsAllowedUntil($order),
            /*
             * When each step happened, for the timeline on the tracking
             * screen and the receipt ("Preparing 19:02"). Read from the
             * order's own history.
             */
            'status_history' => self::statusHistory($order),
            // The restaurant's slug, for the logo bundled with the app.
            'restaurant_slug' => $order->branch?->restaurant?->slug,
            // The restaurant's own logo, small, for the iPhone's Live
            // Activity: the app downloads it when the card starts (close-out).
            'restaurant_logo_url' => self::logoUrl($order),
            // The cover photo, for the top of the tracking screen when the
            // build has no map.
            'restaurant_cover_url' => self::coverUrl($order),

            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            // Translated from a fixed list; a restaurant's own words are
            // never shown to the customer (audit NF-026).
            'cancellation_reason' => self::cancellationMessage($order),
            'cancellation_code' => $order->cancellation_code,
        ];
    }

    /**
     * Where the order is now.
     *
     * The driver's position is released only while there is a live delivery
     * carrying this order, and only the single current fix - never the history
     * of where that person has been. Once the delivery ends, the position
     * stops being returned: a customer is owed the progress of their own
     * order, not continued sight of a courier who has moved on.
     */
    public static function tracking(Order $order, ?Delivery $delivery): array
    {
        $branch = $order->branch;

        $tracking = [
            'order' => [
                'id' => $order->public_id,
                'reference' => $order->reference,
                'status' => $order->status->value,
                'is_active' => ! $order->status->isTerminal() && ! $order->isScheduled(),
                'scheduled_for' => $order->getAttribute('scheduled_for')?->toIso8601String(),
                'placed_at' => $order->placed_at?->toIso8601String(),
                'delivered_at' => $order->delivered_at?->toIso8601String(),
                'fulfilment' => $order->getAttribute('fulfilment') ?? 'delivery',
                // The time of each step, so the timeline fills in as the
                // order moves without reading the whole receipt again.
                'status_history' => self::statusHistory($order),
                // When it should arrive by the kitchen's own prep time,
                // until a driver is found and the delivery's estimate
                // (delivery.dropoff_eta_at) takes over (close-out).
                'estimated_arrival_at' => ($order->getAttribute('fulfilment') ?? 'delivery') === 'pickup'
                    ? null
                    : self::kitchenArrival($order)?->toIso8601String(),
            ],

            'delivery_failure' => self::deliveryFailure($order),

            'pickup' => [
                'restaurant' => $order->restaurant_name ?? $branch?->restaurant?->name,
                'branch' => $branch?->name,
                // Where to collect a pickup order (G-131).
                'address' => $branch?->getAttribute('address'),
                // A restaurant's own address is public information.
                'lat' => $branch === null ? null : (float) $branch->lat,
                'lng' => $branch === null ? null : (float) $branch->lng,
            ],

            'dropoff' => [
                'lat' => $order->address_snapshot['lat'] ?? null,
                'lng' => $order->address_snapshot['lng'] ?? null,
                'address' => $order->address_snapshot['address'] ?? null,
            ],

            // Told by the server, so three clients do not each invent a rate.
            'poll_after_seconds' => 5,

            // As on the order: the call-back row shows while this is ahead.
            'calls_allowed_until' => self::callsAllowedUntil($order),
        ];

        if ($delivery === null) {
            $tracking['delivery'] = null;
            $tracking['driver'] = null;
            $tracking['chat'] = null;

            return $tracking;
        }

        $tracking['delivery'] = [
            'stage' => $delivery->stage->value,
            'stage_label' => $delivery->stage->customerLabel(),
            'pickup_eta_at' => $delivery->pickup_eta_at?->toIso8601String(),
            'dropoff_eta_at' => $delivery->dropoff_eta_at?->toIso8601String(),
        ];

        $driver = $delivery->driver;

        if ($driver === null) {
            $tracking['driver'] = null;
            $tracking['chat'] = null;

            return $tracking;
        }

        // The chat with the driver (package "After ordering"): whether it can
        // be opened and how many of the driver's messages are unread.
        $tracking['chat'] = app(DeliveryChat::class)->badge($delivery, 'customer');

        $location = $delivery->stage->isActive() ? $driver->currentLocation : null;
        // Asked of the Drivers module, which owns vehicles (DriverCards).
        $card = app(DriverCards::class)->forCustomer((int) $driver->getKey());

        $tracking['driver'] = [
            // A first name, because that is what you need to greet someone at
            // a gate. Not a surname, a photo, a plate history or a phone
            // number.
            'first_name' => self::firstName($driver->user?->name),
            'vehicle_type' => $driver->activeVehicle?->type,
            // The vehicle's model and plate, to recognise it in the street
            // (the lock-screen card's bottom row). Null when not on file.
            'vehicle_model' => $card?->vehicleModel,
            'plate' => $card?->plate,

            // A proxy number when one is configured, and null when it is not.
            // Never the driver's own number as a fallback.
            'contact' => app(PhoneMasker::class)->maskedNumberFor(
                'order:'.$order->public_id,
                'driver:'.$driver->public_id,
            )['number'],

            'location' => $location === null ? null : [
                'lat' => (float) $location->lat,
                'lng' => (float) $location->lng,
                'recorded_at' => $location->recorded_at->toIso8601String(),
            ],
        ];

        return $tracking;
    }

    /**
     * The chosen slot on the branch's clock, or null for an order for now.
     *
     * @return array{date: string, time: string, timezone: string}|null
     */
    /**
     * When the order should arrive by the kitchen's own prep time, while it
     * is being prepared and before there is a delivery with its own estimate
     * (close-out; KitchenEstimate). Null otherwise.
     */
    public static function kitchenArrival(Order $order): ?CarbonInterface
    {
        if (! in_array($order->status, [OrderStatus::Accepted, OrderStatus::Preparing, OrderStatus::Ready], true)) {
            return null;
        }
        $at = $order->getAttribute('estimated_arrival_at');

        return $at instanceof CarbonInterface ? $at : null;
    }

    /**
     * The restaurant's logo for the order card on the lock screen: the
     * smallest stored size still at least 120 pixels wide, as a JPEG any
     * phone reads; the main logo when there are no sizes; null when the
     * restaurant has no logo.
     */
    public static function logoUrl(Order $order): ?string
    {
        $restaurant = $order->branch?->restaurant;
        if (! $restaurant instanceof Restaurant) {
            return null;
        }

        $logo = RestaurantImages::present($restaurant);
        $best = $logo['logo_url'];
        // Largest first: the last one still wide enough is the smallest.
        foreach ($logo['logo_sizes'] as $size) {
            if ($size['width'] >= 120 && $size['jpeg'] !== null) {
                $best = $size['jpeg'];
            }
        }

        return $best;
    }

    public static function coverUrl(Order $order): ?string
    {
        $branch = $order->branch;
        $restaurant = $branch?->restaurant;
        if (! $restaurant instanceof Restaurant) {
            return null;
        }

        $cover = RestaurantImages::present($restaurant, $branch);
        $best = $cover['cover_url'];
        // The smallest copy at least 800 wide: the header is phone-wide.
        foreach ($cover['cover_sizes'] as $size) {
            if ($size['width'] >= 800 && $size['jpeg'] !== null) {
                $best = $size['jpeg'];
            }
        }

        return $best;
    }

    private static function scheduledLocal(Order $order): ?array
    {
        $for = $order->getAttribute('scheduled_for');

        if ($for === null) {
            return null;
        }

        $branch = $order->getRelationValue('branch') ?? $order->branch;
        $timezone = (string) ($branch?->getAttribute('timezone') ?: app(CityDirectory::class)->timezone($branch === null ? null : (int) $branch->getAttribute('city_id')));
        $local = CarbonImmutable::instance($for)->setTimezone($timezone);

        return ['date' => $local->format('Y-m-d'), 'time' => $local->format('H:i'), 'timezone' => $timezone];
    }

    private static function firstName(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        return explode(' ', trim($name))[0];
    }

    private static function cancellationMessage(Order $order): ?string
    {
        if ($order->cancelled_at === null && $order->cancellation_code === null) {
            return null;
        }

        $code = CancellationReason::tryFrom((string) $order->cancellation_code);

        return ($code ?? CancellationReason::Operations)->message();
    }
}
