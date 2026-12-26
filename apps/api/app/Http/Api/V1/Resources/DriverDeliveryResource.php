<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Deliveries\DeliveryChat;
use App\Application\Deliveries\DeliveryProofs;
use App\Application\Handover\HandoverService;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\PickupCode;
use App\Domain\Providers\PhoneMasker;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\DeliveryFailure;
use App\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The delivery as its assigned driver sees it.
 *
 * Nothing here touches handover_codes. There is no field for the code, no
 * relation loaded that contains it, and no branch of this method that could
 * produce it - the driver's device is never given the value it is checking
 * against, because that was exactly the weakness of the old on-device PIN.
 */
final class DriverDeliveryResource
{
    public static function make(Delivery $delivery): array
    {
        $order = $delivery->order;
        $branch = $order->branch;
        // The copy taken at placement, not the live saved address (G-136).
        $address = self::placedOrder($order)->dropoff();
        $stage = $delivery->stage;

        return [
            'id' => $delivery->public_id,
            'stage' => $stage->value,
            'stage_label' => $stage->label(),

            // One action per stage. The app renders this and nothing else as a
            // filled button, so a rider in traffic is never asked to choose.
            'primary_action' => $stage->primaryAction(),
            'next_stage' => $stage->allowedNext()[0]->value ?? null,

            // The failed-delivery report (audit G-131): open once the food is
            // collected; "customer not reachable" only from this time on.
            'failure' => self::failureWindow($delivery),

            // The chat with the customer (package "After ordering"): whether
            // it can be opened and how many unread messages wait - the badge.
            'chat' => app(DeliveryChat::class)->badge($delivery, 'driver'),

            'payout_centimes' => $delivery->payout_centimes,
            // What the payout is in: the order's currency (audit NF-050).
            'payout_currency' => (string) ($delivery->getAttribute('payout_currency') ?? 'CDF'),
            'pickup_eta_at' => $delivery->pickup_eta_at?->toIso8601String(),
            'dropoff_eta_at' => $delivery->dropoff_eta_at?->toIso8601String(),

            'pickup' => [
                // Shown at the counter; the restaurant sees the same code (portal redesign).
                'code' => in_array($stage, [DeliveryStage::Assigned, DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant], true) ? PickupCode::for((string) $delivery->public_id) : null,
                'restaurant' => $branch->restaurant->name,
                'branch' => $branch->name,
                'address' => $branch->address,
                'lat' => $branch->lat,
                'lng' => $branch->lng,
                // One number for "Call" and the order details (report D6).
                'phone' => $branch->phoneForDrivers(),
            ],

            /*
             * Released only once the driver is actually carrying the order.
             *
             * Before pickup they need to reach the restaurant, not the
             * customer, and a driver whose delivery is later reassigned should
             * not be left holding someone's address and phone number.
             */
            'dropoff' => $stage->hasCustomerOrder() ? [
                'name' => $order->customer->name,
                'address' => $address['address'],
                'instructions' => $address['instructions'],
                'landmark' => $address['landmark'],
                'lat' => $address['lat'],
                'lng' => $address['lng'],
                /*
                 * A proxy number, never the customer's own.
                 *
                 * With no masking provider configured this is null and `call`
                 * says why, so the app shows calling as unavailable instead of
                 * handing a driver a stranger's personal number.
                 */
                'phone' => self::maskedCustomerNumber($delivery),
                'call' => self::callAvailability(),
            ] : [
                'area' => self::placedOrder($order)->dropoffArea(),
                'grid_distance' => $delivery->dropoff_grid_distance,
            ],

            'order' => [
                'reference' => $order->reference,
                /*
                 * What to collect at the door (audit G-109). Zero when the
                 * customer already paid by mobile money; the driver used to
                 * be told nothing either way. From the way to pay and a
                 * payment that succeeded, never a pending one (review F2).
                 */
                // Cash orders only, never one paid online (review F2), with
                // the checkout tip on top (tracker #54).
                'cash_to_collect_centimes' => HandoverService::cashDue(self::placedOrder($order)),
                /*
                 * The customer's tip, all of it the driver's (tracker #54).
                 * Also on the offer now, so the driver knows the whole pay
                 * before accepting (staging report D5, the owner's call).
                 * Part of the cash above when it is collected at the door.
                 */
                'tip_centimes' => (int) ($order->getAttribute('tip_centimes') ?? 0),
                'currency' => $order->getAttribute('currency') ?? 'CDF',
                'items' => $order->items->map(fn ($item): array => [
                    'name' => $item->name,
                    'quantity' => $item->quantity,
                    'notes' => $item->notes,
                ])->values()->all(),
            ],

            'handover' => [
                // Whether a code is expected, how many tries are left, and
                // whether it has locked. Never the code, and never its hash.
                'required' => true,
                'attempts_remaining' => $delivery->handoverCode?->attemptsRemaining()
                    ?? (int) config('handover.max_attempts'),
                'locked' => (bool) $delivery->handoverCode?->isLocked(),
            ],

            /*
             * Proof of delivery (feature #41): whether a photo is needed
             * before the code, whether one was taken, and whether the
             * customer asked for the order to be left at the door - which
             * the driver may then do with a photo instead of the code, when
             * there is nothing left to collect.
             */
            'proof' => [
                'photo_required' => app(DeliveryProofs::class)->isRequired($delivery),
                'photo_taken' => $delivery->getAttribute('proof_photo_path') !== null,
                'taken_at' => $delivery->getAttribute('proof_photo_taken_at')?->toIso8601String(),
                'leave_at_door' => (bool) $order->getAttribute('leave_at_door'),
                // The same cash rule as the hand-over (review F2, B5).
                'can_leave_at_door' => (bool) $order->getAttribute('leave_at_door')
                    && ! self::placedOrder($order)->isAwaitingPayment()
                    && HandoverService::cashDue(self::placedOrder($order)) === 0,
            ],
        ];
    }

    private static function maskedCustomerNumber(Delivery $delivery): ?string
    {
        $masker = app(PhoneMasker::class);

        if (! $masker->isConfigured() || $delivery->driver === null) {
            return null;
        }

        return $masker->maskedNumberFor(
            'driver:'.$delivery->driver->public_id,
            'customer:'.$delivery->order->customer->public_id,
        )['number'];
    }

    /**
     * @return array{available: bool, reason?: string, method?: string}
     */
    private static function callAvailability(): array
    {
        $masker = app(PhoneMasker::class);

        return $masker->isConfigured()
            ? ['available' => true, 'method' => $masker->name()]
            : ['available' => false, 'reason' => 'masking_not_configured'];
    }

    /**
     * @return array{can_report: bool, unreachable_after: ?string, reasons: array<int, string>}
     */
    private static function failureWindow(Delivery $delivery): array
    {
        $stage = $delivery->getAttribute('stage');
        $canReport = (bool) ($stage instanceof DeliveryStage
            && in_array($stage->value, ['pickedUp', 'toCustomer', 'arrived', 'handover'], true));
        $arrivedAt = $canReport
            ? DeliveryEvent::query()->where('delivery_id', $delivery->id)->where('to_stage', 'arrived')->max('occurred_at')
            : null;

        return [
            'can_report' => $canReport,
            'unreachable_after' => $arrivedAt === null
                ? null
                : Carbon::parse($arrivedAt)
                    ->addMinutes((int) config('orders.failed_delivery_wait_minutes', 10))
                    ->toIso8601String(),
            'reasons' => DeliveryFailure::REASONS,
        ];
    }

    private static function placedOrder(Model $order): Order
    {
        assert($order instanceof Order);

        return $order;
    }
}
