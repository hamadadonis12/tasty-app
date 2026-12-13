<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Audit\AuditLogger;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Domain\Deliveries\DeliveryStage;
use App\Models\Delivery;
use App\Models\DriverLocation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deliveries nobody is moving, handed to a person (staging report R1, P3
 * and bug 6).
 *
 * On staging two orders sat "On the way" for days and a ready order got no
 * driver, and nobody was told: the admin overview only listed them as late
 * ("11318 min past the arrival time"). Every minute this:
 *
 *  - escalates a ready order that has had no driver for
 *    dispatch.no_driver_alert_minutes;
 *  - for a delivery that has not moved for dispatch.stuck_alert_minutes:
 *    when the driver has not collected the food and their app has gone
 *    silent, gives the order back to dispatch so another driver can take
 *    it (the food is still at the restaurant, nobody is coming for it);
 *    otherwise escalates it - with the food in a bag only a person can
 *    decide (call the driver, mark it delivered, or cancel).
 *
 * An escalation is written once per delivery (escalated_at and the reason),
 * shown in the admin console ("Needs help", the overview's "Needs action"),
 * sent to the alerts channel (Slack when set up, docs/ops/monitoring.md) and
 * kept in the audit trail. It clears when the delivery moves again.
 */
final class StrandedDeliveries
{
    public const NO_DRIVER = 'no_driver';

    public const STUCK = 'stuck';

    public const STUCK_WITH_FOOD = 'stuck_with_food';

    private const WORKING = ['assigned', 'toRestaurant', 'atRestaurant', 'pickedUp', 'toCustomer', 'arrived', 'handover'];

    public function __construct(
        private readonly DeliveryStateMachine $stages,
        private readonly DispatchService $dispatch,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{no_driver: int, stuck: int, released: int} */
    public function watch(): array
    {
        $result = ['no_driver' => 0, 'stuck' => 0, 'released' => 0];

        $noDriverMinutes = max(1, (int) config('dispatch.no_driver_alert_minutes', 5));

        Delivery::query()
            ->where('stage', DeliveryStage::OfferPending->value)
            ->whereNull('driver_id')
            ->whereNull('escalated_at')
            ->where('created_at', '<=', now()->subMinutes($noDriverMinutes))
            ->with('order')
            ->orderBy('id')
            ->each(function (Delivery $delivery) use (&$result, $noDriverMinutes): void {
                if ($this->escalate($delivery, self::NO_DRIVER, sprintf(
                    'Order %s has had no driver for over %d minutes. Give it to a driver on the live map, or call the restaurant.',
                    $delivery->orderReference() ?? $delivery->public_id,
                    $noDriverMinutes,
                ))) {
                    $result['no_driver']++;
                }
            });

        $stuckMinutes = max(5, (int) config('dispatch.stuck_alert_minutes', 30));
        $silentAfter = now()->subMinutes(max(1, (int) config('dispatch.offline_after_silent_minutes', 10)));

        Delivery::query()
            ->whereIn('stage', self::WORKING)
            ->whereNotNull('driver_id')
            ->whereNull('escalated_at')
            ->where('updated_at', '<', now()->subMinutes($stuckMinutes))
            ->with(['order', 'driver'])
            ->orderBy('id')
            ->each(function (Delivery $delivery) use (&$result, $silentAfter, $stuckMinutes): void {
                /** @var DeliveryStage $stage */
                $stage = $delivery->stage;
                $reference = $delivery->orderReference() ?? $delivery->public_id;

                if (! $stage->hasCustomerOrder() && $this->driverSilentSince($delivery, $silentAfter)) {
                    if ($this->release($delivery)) {
                        $result['released']++;

                        return;
                    }
                }

                $withFood = $stage->hasCustomerOrder();
                if ($this->escalate($delivery, $withFood ? self::STUCK_WITH_FOOD : self::STUCK, sprintf(
                    $withFood
                        ? 'Order %s has not moved for over %d minutes and the driver has the food. Call the driver; mark it delivered or cancel it.'
                        : 'Order %s has not moved for over %d minutes. Call the driver, or give the order to another driver.',
                    $reference,
                    $stuckMinutes,
                ))) {
                    $result['stuck']++;
                }
            });

        return $result;
    }

    /** The driver's app has sent no position since $since (or never). */
    private function driverSilentSince(Delivery $delivery, \DateTimeInterface $since): bool
    {
        $locationId = $delivery->driver?->getAttribute('current_location_id');
        if ($locationId === null) {
            return true;
        }

        $at = DriverLocation::query()->whereKey($locationId)->value('recorded_at');

        return $at === null || Carbon::parse((string) $at)->lt($since);
    }

    /** Back to dispatch, by the system; false if it could not be done. */
    private function release(Delivery $delivery): bool
    {
        try {
            $replacement = $this->stages->reassign(
                $delivery,
                null,
                'The driver’s app went silent before collecting the food; given back to dispatch.',
            );
        } catch (Throwable $e) {
            Log::warning('A stuck delivery could not be given back to dispatch.', ['delivery_id' => $delivery->id, 'error' => $e->getMessage()]);

            return false;
        }

        try {
            $this->dispatch->redispatch($replacement->fresh() ?? $replacement);
        } catch (Throwable $e) {
            // The replacement waits in the queue; the next run escalates it
            // if nobody takes it.
            Log::warning('Re-dispatch after a silent driver failed.', ['delivery_id' => $replacement->id, 'error' => $e->getMessage()]);
        }

        Log::channel('alerts')->warning(sprintf(
            'Order %s was given back to dispatch: its driver’s app went silent before collecting the food.',
            $delivery->orderReference() ?? $delivery->public_id,
        ), ['alert' => 'delivery_released']);

        return true;
    }

    /**
     * Mark it for a person, once. Written without touching updated_at, so
     * "not moving since" stays true for the dashboard and the live map.
     */
    private function escalate(Delivery $delivery, string $reason, string $message): bool
    {
        $written = DB::table('deliveries')
            ->where('id', $delivery->id)
            ->whereNull('escalated_at')
            ->update(['escalated_at' => now(), 'escalation_reason' => $reason]);

        if ($written === 0) {
            return false;
        }

        $this->audit->record('delivery.escalated', $delivery, null, $reason);
        Log::channel('alerts')->critical($message, [
            'alert' => 'delivery_'.$reason,
            'delivery_id' => $delivery->public_id,
        ]);

        return true;
    }
}
