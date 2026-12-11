<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Drivers\DriverAvailability;
use App\Application\Events\DomainEvents;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Events\OrderCancelled;
use App\Events\OrderCancelling;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\DispatchOffer;
use App\Models\Driver;

/**
 * Fulfilment's side of an order being cancelled (tracker G-97, G-181).
 *
 * Ordering used to close the order's delivery itself, writing three of
 * Fulfilment's tables and the drivers' queue. It now says "this order is
 * being cancelled" and "it is cancelled", and this class does the rest, in
 * the same transaction and the same lock order as before.
 */
final class DeliveriesFollowOrder
{
    private const OPEN = [DeliveryStage::Delivered, DeliveryStage::Cancelled, DeliveryStage::Reassigned];

    public function __construct(
        private readonly EventBus $events,
        private readonly DomainEvents $domainEvents,
        private readonly DriverAvailability $availability,
    ) {}

    /**
     * Lock the order's live deliveries before the order row is locked
     * (audit G-97, docs/architecture/locking.md): delivery rows first, by
     * id, the order in which an offer acceptance takes them.
     */
    public function lockLiveDeliveries(OrderCancelling $event): void
    {
        Delivery::where('order_id', $event->orderId)
            ->whereNotIn('stage', array_map(fn (DeliveryStage $s): string => $s->value, self::OPEN))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
    }

    /**
     * A cancelled order takes its delivery with it.
     *
     * Before this, cancelling an order left its delivery open: drivers kept
     * being offered it and could be paid for food nobody wanted (audit G-133,
     * N-04). Open offers are closed and the driver is freed at once.
     */
    public function close(OrderCancelled $event): void
    {
        $live = Delivery::where('order_id', $event->orderId)
            ->whereNotIn('stage', array_map(fn (DeliveryStage $s): string => $s->value, self::OPEN))
            ->lockForUpdate()
            ->get();

        foreach ($live as $delivery) {
            /** @var DeliveryStage $from */
            $from = $delivery->stage;

            $delivery->forceFill([
                'stage' => DeliveryStage::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => $event->reason ?? 'order_cancelled',
            ])->save();

            DeliveryEvent::create([
                'delivery_id' => $delivery->id,
                'from_stage' => $from->value,
                'to_stage' => DeliveryStage::Cancelled->value,
                'actor_type' => $event->actorUserId === null ? 'system' : 'user',
                'actor_id' => $event->actorUserId,
                'actor_user_id' => $event->actorUserId,
                // A code; the order's own history carries its reason (NF-054).
                'reason' => 'order_cancelled',
                'occurred_at' => now(),
            ]);

            $offered = DispatchOffer::where('delivery_id', $delivery->id)->where('status', 'offered');
            $askedDrivers = (clone $offered)->pluck('driver_id');
            $offered->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);

            // Drivers who were being asked are free for other orders at once,
            // and told, so the offer leaves their screen (audit NF-043).
            $this->availability->freeAllFromNow($askedDrivers->all());

            foreach (Driver::whereIn('id', $askedDrivers)->get() as $asked) {
                $this->events->offerTaken($asked, $delivery);
            }

            $this->availability->freeFromNow($delivery->driver);

            $this->events->deliveryStageChanged($delivery, $from->value, DeliveryStage::Cancelled->value);
            $this->domainEvents->deliveryStageChanged($delivery, $from->value, DeliveryStage::Cancelled->value, $event->actorUserId === null ? 'system' : 'admin');
        }
    }
}
