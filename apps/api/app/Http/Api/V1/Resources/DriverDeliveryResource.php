<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Domain\Deliveries\DeliveryStage;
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

            'payout_centimes' => $delivery->payout_centimes,
            // What the payout is in: the order's currency (audit NF-050).
            'payout_currency' => (string) ($delivery->getAttribute('payout_currency') ?? 'CDF'),
            'pickup_eta_at' => $delivery->pickup_eta_at?->toIso8601String(),
            'dropoff_eta_at' => $delivery->dropoff_eta_at?->toIso8601String(),

            'pickup' => [
                'restaurant' => $branch->restaurant->name,
                'branch' => $branch->name,
                'address' => $branch->address,
                'lat' => $branch->lat,
                'lng' => $branch->lng,
                'phone' => $branch->contact_phone,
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
                 * be told nothing either way.
                 */
                'cash_to_collect_centimes' => self::placedOrder($order)->paymentState() === 'cash_on_delivery'
                    ? (int) $order->getAttribute('total_centimes')
                    : 0,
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
