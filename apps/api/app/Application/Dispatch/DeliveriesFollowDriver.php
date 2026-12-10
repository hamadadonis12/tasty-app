<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Audit\AuditLogger;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Domain\Deliveries\DeliveryStage;
use App\Events\DriverLostApproval;
use App\Events\DriverRemovedFromDispatch;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Fulfilment's side of a driver being taken off the road (tracker G-181,
 * audit NF-040).
 *
 * The Drivers module used to expire the driver's offers and reassign their
 * deliveries itself, writing Fulfilment's tables. It now announces the
 * decision and Fulfilment acts here, inside the same transaction, which
 * already holds the driver row.
 */
final class DeliveriesFollowDriver
{
    public function __construct(
        private readonly DeliveryStateMachine $deliveries,
        private readonly AuditLogger $audit,
    ) {}

    /** Nobody keeps being asked to deliver for us (audit NF-040). */
    public function closeOffers(DriverRemovedFromDispatch $event): void
    {
        DispatchOffer::where('driver_id', $event->driverId)
            ->where('status', 'offered')
            ->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);
    }

    /**
     * The deliveries they hold.
     *
     * Before pickup each goes to another driver at once. Once they are
     * carrying the food it cannot be taken back from here, so the decision
     * stands but is loudly flagged for the admin to follow up by phone.
     */
    public function reassignHeldDeliveries(DriverLostApproval $event): void
    {
        $driver = Driver::query()->find($event->driverId);
        $actor = User::query()->find($event->actorUserId);

        if ($driver === null || $actor === null) {
            return;
        }

        // Every delivery they hold: two when carried together (G-124).
        foreach ($driver->liveDeliveries()->get() as $live) {
            /** @var DeliveryStage $stage */
            $stage = $live->stage;

            if ($stage->hasCustomerOrder()) {
                $this->audit->record(
                    action: 'driver.suspended_with_food',
                    subject: $live,
                    actor: $actor,
                    reason: $event->reason,
                );
                Log::warning('A driver lost approval while carrying an order.', [
                    'driver_id' => $driver->id, 'delivery_id' => $live->id,
                ]);
            } else {
                $this->deliveries->reassign(
                    $live,
                    $actor,
                    __('The driver is no longer approved: :reason', ['reason' => (string) $event->reason]),
                );
            }
        }
    }
}
