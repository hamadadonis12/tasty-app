<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Orders\OrderAdjustments;
use App\Application\Orders\OrderScheduling;
use App\Application\Orders\PreparationSuggestion;
use App\Domain\Accounts\Permission;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\PickupCode;
use App\Domain\Disputes\DisputeReason;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\PhoneMasker;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Support\SystemText;
use Illuminate\Database\Eloquent\Model;

/**
 * An order as the restaurant sees it.
 *
 * The driver block is the sensitive part. A restaurant needs to know who is
 * collecting, on what, and when - and nothing else. No phone number, no
 * documents, no location history, and no identifier they could use to look a
 * driver up. There is deliberately no endpoint that lists drivers either, so
 * this is the only place a restaurant ever sees one.
 */
final class OwnerOrderResource
{
    public static function make(Order $order, bool $detailed = false): array
    {
        $payload = [
            'id' => $order->public_id,
            'reference' => $order->reference,
            'status' => $order->status->value,
            // The shared status words (report P9, R8).
            'status_label' => $order->status->labelWith($order->delivery?->stage),
            'placed_at' => $order->placed_at?->toIso8601String(),
            // When the kitchen took it: the printed ticket shows it, and
            // automatic printing prints only orders accepted after it was
            // switched on.
            'accepted_at' => $order->getAttribute('accepted_at') instanceof \DateTimeInterface
                ? $order->getAttribute('accepted_at')->format(\DateTimeInterface::ATOM)
                : null,
            // Accepted by the branch's automatic acceptance, and the
            // preparation time it was accepted with (restaurant ops, item 3).
            'auto_accepted_at' => $order->getAttribute('auto_accepted_at')?->toIso8601String(),
            'preparation_minutes' => $order->getAttribute('preparation_minutes'),
            'ready_at' => $order->ready_at?->toIso8601String(),
            // When the kitchen said it would be ready (KitchenEstimate): the
            // ticket shows "Ready by" with a countdown.
            'estimated_ready_at' => $order->getAttribute('estimated_ready_at')?->toIso8601String(),
            // The arrival time first given to the customer, for the detail page.
            'promised_arrival_at' => $order->getAttribute('promised_arrival_at')?->toIso8601String(),
            // A new order: the minutes to offer when accepting, from how long
            // this branch took on similar orders (null: use the default).
            'suggested_preparation_minutes' => $order->status === OrderStatus::Placed
                ? app(PreparationSuggestion::class)->for($order)
                : null,
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'total_centimes' => $order->total_centimes,
            // Paid, waiting, cash to collect, or owed back (audit NF-023).
            'payment_state' => $order->paymentState(),
            // Cash to the driver, or a mobile-money network paid up front (CA-14).
            'payment_method' => $order->paymentMethod()->value,

            'currency' => $order->currency ?? 'CDF',
            'item_count' => $order->items->sum('quantity'),
            'customer_name' => $order->customer->name,

            // Which stages this restaurant may move the order to. The kitchen
            // owns accepted, preparing and ready; everything after belongs to
            // dispatch and the driver. Cancelling (with a reason) is offered
            // until the driver has the food (audit OP-02).
            'available_stages' => array_values(array_map(
                fn ($s): string => $s->value,
                array_filter(
                    $order->status->allowedNextFor($order->isPickup()),
                    fn ($s): bool => $s->isKitchenOwned()
                        // A pickup order is closed out at the counter (G-131).
                        || ($s === OrderStatus::Delivered && $order->isPickup())
                        || ($s === OrderStatus::Cancelled && $order->status !== OrderStatus::PickedUp && self::mayCancel()),
                ),
            )),

            // Collected by the customer, or delivered by a driver (G-131).
            'fulfilment' => $order->getAttribute('fulfilment') ?? 'delivery',

            /*
             * Ordered for later (G-124): the time the customer wants it, and
             * about when the kitchen gets it. Nothing to start before then;
             * it arrives as a new order at release.
             */
            'scheduled_for' => $order->getAttribute('scheduled_for')?->toIso8601String(),
            'releases_at' => $order->isScheduled() ? app(OrderScheduling::class)->releaseAt($order)?->toIso8601String() : null,
            'released_at' => $order->getAttribute('released_at')?->toIso8601String(),

            /*
             * The customer's tip for the driver (tracker #54). Shown so the
             * restaurant is not surprised by it, and never counted as theirs:
             * total_centimes above, the reports and the statements leave it out.
             */
            'driver_tip_centimes' => (int) ($order->getAttribute('tip_centimes') ?? 0),

            // Busy mode, adjustments and failed deliveries, at a glance.
            'adjusted_centimes' => (int) ($order->getAttribute('adjusted_centimes') ?? 0),
            'delivery_failed' => $order->getAttribute('delivery_failed_at') !== null,

            'driver' => self::driver($order->delivery ?? $order->deliveries->last()),
        ];

        if (! $detailed) {
            return $payload;
        }

        return $payload + [
            'items' => $order->items->map(fn ($item): array => [
                'name' => $item->name,
                'quantity' => $item->quantity,
                'unit_price_centimes' => $item->unit_price_centimes,
                'line_total_centimes' => $item->line_total_centimes,
                'notes' => $item->notes,
                // A combo's dishes, as they were when ordered (audit G-125).
                'components' => array_map(fn (array $c): array => [
                    'item_id' => $c['item_id'] ?? null, 'name' => $c['name'] ?? '', 'quantity' => (int) ($c['quantity'] ?? 1),
                ], is_array($item->getAttribute('components')) ? $item->getAttribute('components') : []),
                'modifiers' => $item->modifiers->map(fn ($m): array => [
                    'name' => $m->name,
                    'price_delta_centimes' => $m->price_delta_centimes,
                ])->values()->all(),
            ])->values()->all(),

            // For the printed kitchen ticket: which kitchen.
            'restaurant_name' => (string) ($order->getAttribute('restaurant_name') ?? self::branchName($order, restaurant: true)),
            'branch_name' => (string) ($order->getAttribute('branch_name') ?? self::branchName($order, restaurant: false)),

            'subtotal_centimes' => $order->subtotal_centimes,
            'delivery_fee_centimes' => $order->delivery_fee_centimes,
            'small_order_fee_centimes' => (int) ($order->getAttribute('small_order_fee_centimes') ?? 0),
            // The busy-time delivery fee the customer paid (tracker G-124).
            'busy_fee_centimes' => (int) ($order->getAttribute('busy_fee_centimes') ?? 0),
            'tax' => OrderMoney::tax($order),

            // Items taken off after the order was placed (G-131).
            'adjustments' => OrderMoney::adjustments($order),
            // The discount and who pays it (QA R3): without it, subtotal plus
            // delivery did not add up to the total, and the restaurant could
            // not see that TastyLife paid a voucher.
            'discount' => OrderMoney::discount($order),
            // Refunds and credits settled on this order's disputes, and
            // whether each comes off the restaurant's next statement (QA D10).
            'refunds' => OrderMoney::refunds($order, forRestaurant: true),
            // Disputes on this order, so the restaurant adds details to an
            // open one instead of being refused a second (QA D11).
            'disputes' => $order->disputes()->orderBy('id')->get()->map(fn ($d): array => [
                'id' => (string) $d->getAttribute('public_id'),
                'opened_by_party' => (string) $d->getAttribute('opened_by_party'),
                'reason_code' => (string) $d->getAttribute('reason_code'),
                'reason' => DisputeReason::tryFrom((string) $d->getAttribute('reason_code'))?->label(),
                'description' => $d->getAttribute('description'),
                'status' => (string) $d->getAttribute('status'),
                'resolution_code' => $d->getAttribute('resolution_code'),
                'resolution_amount_minor' => $d->getAttribute('resolution_amount_minor'),
                'created_at' => $d->getAttribute('created_at')?->toIso8601String(),
            ])->values()->all(),
            // Which lines can still be reduced, and by how much.
            'adjustable' => in_array($order->status, OrderAdjustments::ADJUSTABLE, true),
            'item_lines' => self::itemLines($order),

            // A stored code is worded here; a typed note is shown as typed.
            'cancellation_reason' => SystemText::render($order->cancellation_reason),
            'cancellation_code' => $order->cancellation_code,
            // In the reader's language (audit NF-130).
            'cancellation_message' => $order->cancellation_code === null
                ? null
                : (CancellationReason::tryFrom($order->cancellation_code) ?? CancellationReason::Operations)->message(),

            // The area, not the doorstep. A restaurant has no operational need
            // for the customer's exact address - the driver delivers it.
            'delivery_area' => $order->dropoffArea(),
        ];
    }

    /**
     * Exactly five facts, and only once a driver is assigned.
     */
    /**
     * The lines, by id, for taking something off (audit G-131).
     *
     * @return array<int, array{id: string, name: string, quantity: int}>
     */
    private static function itemLines(Order $order): array
    {
        $lines = [];

        foreach (OrderItem::query()->where('order_id', $order->getKey())->orderBy('id')->get() as $item) {
            $lines[] = [
                'id' => (string) $item->getAttribute('public_id'),
                'name' => (string) $item->getAttribute('name'),
                'quantity' => (int) $item->getAttribute('quantity'),
            ];
        }

        return $lines;
    }

    /** The kitchen's names from the branch, for orders older than their snapshot. */
    private static function branchName(Order $order, bool $restaurant): string
    {
        $branch = $order->getRelationValue('branch');
        if (! $branch instanceof Model) {
            return '';
        }

        $owner = $restaurant ? $branch->getRelationValue('restaurant') : $branch;

        return $owner instanceof Model ? (string) $owner->getAttribute('name') : '';
    }

    private static function driver(?Delivery $delivery): ?array
    {
        if ($delivery === null || $delivery->driver_id === null) {
            return null;
        }

        // A delivery that was reassigned away belongs to a driver who is no
        // longer coming, so showing them would be actively misleading.
        if (in_array($delivery->stage, [DeliveryStage::Reassigned, DeliveryStage::Cancelled], true)) {
            return null;
        }

        $driver = $delivery->driver;
        $vehicle = $driver->activeVehicle;

        return [
            // Given name and an initial. Enough to greet the person at the
            // counter, not enough to identify them elsewhere.
            'display_name' => self::displayName($driver->user->name),
            'vehicle_type' => $vehicle?->type->value,
            'vehicle_label' => $vehicle?->type->label(),
            'vehicle_plate' => $vehicle?->plate,
            'pickup_eta_at' => $delivery->pickup_eta_at?->toIso8601String(),
            'stage' => $delivery->stage->value,
            'stage_label' => $delivery->stage->label(),
            // The code the driver shows at the counter, until the food is collected.
            'pickup_code' => in_array($delivery->stage, [DeliveryStage::Assigned, DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant], true)
                ? PickupCode::for((string) $delivery->public_id)
                : null,

            /*
             * Contact only through the masking adapter, and only when one is
             * configured. Unconfigured, this says so plainly rather than
             * falling back to the real number - a restaurant is not owed a
             * driver's personal phone.
             */
            'contact' => self::contact(),
        ];
    }

    private static function contact(): array
    {
        $masker = app(PhoneMasker::class);

        return $masker->isConfigured()
            ? ['available' => true, 'method' => $masker->name()]
            : ['available' => false, 'reason' => 'masking_not_configured'];
    }

    private static function displayName(string $fullName): string
    {
        $parts = preg_split('/\s+/', trim($fullName)) ?: [];
        $first = $parts[0] ?? '';
        $surnameInitial = isset($parts[1]) ? mb_substr($parts[1], 0, 1).'.' : '';

        return trim($first.' '.$surnameInitial);
    }

    /** Cancel is shown only to someone allowed to use it (audit NF-026). */
    private static function mayCancel(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $user->hasPermissionTo(Permission::OwnerOrderCancel->value);
    }
}
