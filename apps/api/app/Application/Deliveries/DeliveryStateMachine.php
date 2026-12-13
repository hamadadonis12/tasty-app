<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Audit\AuditLogger;
use App\Application\Drivers\DriverAvailability;
use App\Application\Events\DomainEvents;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\DeliveryCancelledByOperations;
use App\Events\DeliveryDelivered;
use App\Events\DeliveryPickedUp;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverLocation;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only code path that changes a delivery stage.
 *
 * The Driver app does not advance stages locally and then tell the server; it
 * asks, and renders whatever comes back. Every accepted move writes an event
 * in the same transaction as the stage change, so the history can never
 * disagree with the current state.
 */
final class DeliveryStateMachine
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EventBus $events,
        private readonly DomainEvents $domainEvents,
        private readonly DriverAvailability $availability,
    ) {}

    /**
     * A driver advancing their own delivery one step.
     */
    public function advance(Delivery $delivery, DeliveryStage $to, Driver $driver): Delivery
    {
        return DB::transaction(function () use ($delivery, $to, $driver): Delivery {
            $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();

            if ($delivery->driver_id !== $driver->id) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            $from = $delivery->stage;

            /*
             * Idempotent. A driver tapping twice on a bad connection, or an
             * app retrying a request whose response was lost, must not write
             * two events for one real movement.
             */
            if ($from === $to) {
                return $delivery;
            }

            if (! $from->canTransitionTo($to)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => $to->value,
                    'allowed' => array_map(
                        fn (DeliveryStage $s): string => $s->value,
                        $from->allowedNext()
                    ),
                ]);
            }

            $this->requireNearby($delivery, $to, $driver);

            $this->apply($delivery, $to);
            $this->record($delivery, $from, $to, 'driver', $driver->id);
            $this->syncOrder($delivery, $to);
            $this->events->deliveryStageChanged($delivery, $from->value, $to->value);
            $this->domainEvents->deliveryStageChanged($delivery, $from->value, $to->value, 'driver');

            return $delivery->fresh();
        });
    }

    /**
     * The driver has to be near the place the step is about (audit G-150).
     */
    private function requireNearby(Delivery $delivery, DeliveryStage $to, Driver $driver): void
    {
        if (! (bool) config('dispatch.stage_location_check', true)) {
            return;
        }

        $order = Order::query()->with('branch')->find($delivery->order_id);
        if (! $order instanceof Order) {
            return;
        }
        $branch = $order->getRelationValue('branch');

        $target = match ($to) {
            DeliveryStage::AtRestaurant, DeliveryStage::PickedUp => [
                'lat' => $branch?->getAttribute('lat'), 'lng' => $branch?->getAttribute('lng'), 'place' => __('the restaurant'),
            ],
            DeliveryStage::Arrived => [
                'lat' => $order->dropoff()['lat'], 'lng' => $order->dropoff()['lng'], 'place' => __('the customer'),
            ],
            default => null,
        };

        // Nowhere to compare against (an old order with no coordinates).
        if ($target === null || $target['lat'] === null || $target['lng'] === null) {
            return;
        }

        $here = DriverLocation::query()->whereKey($driver->current_location_id)->first();

        if ($here === null || ! $here->isFresh((int) config('dispatch.stage_location_ttl_seconds', 300))) {
            throw DomainException::of(ErrorCode::LocationStale, [
                'hint' => __('Turn on your location so TastyLife can see you are at :place.', ['place' => $target['place']]),
            ]);
        }

        $metres = 1000 * self::kilometres((float) $here->lat, (float) $here->lng, (float) $target['lat'], (float) $target['lng']);
        $radius = (int) config('dispatch.stage_check_radius_m', 750);

        if ($metres > $radius) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('You look :distance km from :place. Get closer, then try again.', [
                    'distance' => number_format($metres / 1000, 1),
                    'place' => $target['place'],
                ]),
                'distance_m' => (int) round($metres),
                'allowed_m' => $radius,
            ]);
        }
    }

    private static function kilometres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $rad = M_PI / 180;
        $a = sin(($lat2 - $lat1) * $rad / 2) ** 2
            + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lng2 - $lng1) * $rad / 2) ** 2;

        return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Completion, reachable only from the handover verifier.
     *
     * Separate from advance() because DeliveryStage::Handover deliberately
     * allows nothing next: there must be no path by which tapping a button
     * completes a delivery. Only a verified customer code gets here.
     */
    public function completeAfterHandover(Delivery $delivery, Driver $driver): Delivery
    {
        return DB::transaction(function () use ($delivery, $driver): Delivery {
            $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            $from = $delivery->stage;

            if ($from === DeliveryStage::Delivered) {
                return $delivery;
            }

            if ($from !== DeliveryStage::Handover) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => DeliveryStage::Delivered->value,
                    'allowed' => [],
                ]);
            }

            $this->apply($delivery, DeliveryStage::Delivered);
            $this->record($delivery, $from, DeliveryStage::Delivered, 'driver', $driver->id);
            $this->syncOrder($delivery, DeliveryStage::Delivered);
            $this->events->deliveryStageChanged($delivery, $from->value, DeliveryStage::Delivered->value);
            $this->domainEvents->deliveryStageChanged($delivery, $from->value, DeliveryStage::Delivered->value, 'driver');

            // Back in the queue for the next order.
            $this->availability->freeFromNow($driver);

            return $delivery->fresh();
        });
    }

    /**
     * An administrator says the food did arrive (staging report R5).
     *
     * For a delivery whose handover could not be confirmed in the app - the
     * driver's phone died, the code would not go through - but which the
     * customer did receive. Only once the driver has collected the food:
     * before that nothing can have arrived. The reason is mandatory, written
     * to the delivery's history and to the audit trail, and the delivery is
     * marked as completed by operations.
     */
    public function completeByOperations(Delivery $delivery, User $actor, string $reason): Delivery
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'reason' => [__('A reason is required to mark a delivery delivered.')],
            ]);
        }

        return DB::transaction(function () use ($delivery, $actor, $reason): Delivery {
            $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            /** @var DeliveryStage $from */
            $from = $delivery->stage;

            if (! $from->hasCustomerOrder()) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => DeliveryStage::Delivered->value,
                    'allowed' => [],
                    'hint' => __('Only a delivery whose food the driver has collected can be marked delivered.'),
                ]);
            }

            $this->apply($delivery, DeliveryStage::Delivered);
            $delivery->forceFill(['completed_by_operations' => true])->save();
            $this->record($delivery, $from, DeliveryStage::Delivered, 'admin', $actor->id, $reason);
            $this->syncOrder($delivery, DeliveryStage::Delivered);
            $this->events->deliveryStageChanged($delivery, $from->value, DeliveryStage::Delivered->value);
            $this->domainEvents->deliveryStageChanged($delivery, $from->value, DeliveryStage::Delivered->value, 'admin');

            $this->availability->freeFromNow($delivery->driver);

            // Inside the transaction: an unaudited completion cannot exist.
            $this->audit->record(
                action: 'delivery.marked_delivered',
                subject: $delivery,
                actor: $actor,
                reason: $reason,
                before: ['stage' => $from->value],
                after: ['stage' => DeliveryStage::Delivered->value],
            );

            return $delivery->fresh() ?? $delivery;
        });
    }

    /**
     * Administrative cancellation. The reason is mandatory and audited.
     */
    public function cancel(Delivery $delivery, User $actor, string $reason): Delivery
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'reason' => [__('A reason is required to cancel a delivery.')],
            ]);
        }

        return DB::transaction(function () use ($delivery, $actor, $reason): Delivery {
            $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            /** @var DeliveryStage $from */
            $from = $delivery->stage;

            if ($from->isTerminal()) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => DeliveryStage::Cancelled->value,
                    'allowed' => [],
                ]);
            }

            $delivery->forceFill([
                'stage' => DeliveryStage::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ])->save();

            $this->record($delivery, $from, DeliveryStage::Cancelled, 'admin', $actor->id, $reason);
            $this->events->deliveryStageChanged($delivery, $from->value, DeliveryStage::Cancelled->value);
            $this->domainEvents->deliveryStageChanged($delivery, $from->value, DeliveryStage::Cancelled->value, 'admin');

            $this->availability->freeFromNow($delivery->driver);

            // The order goes with it: a cancelled delivery used to leave the
            // order stuck at dispatched or picked up for ever (audit G-133).
            // Ordering cancels its own order, in this transaction (G-181).
            event(new DeliveryCancelledByOperations((int) $delivery->order_id, (int) $actor->id, $reason));

            // Written inside the transaction, so an un-audited intervention is
            // not representable: if this fails, the cancellation rolls back.
            $this->audit->record(
                action: 'delivery.cancelled',
                subject: $delivery,
                actor: $actor,
                reason: $reason,
                before: ['stage' => $from->value],
                after: ['stage' => DeliveryStage::Cancelled->value],
            );

            return $delivery->fresh();
        });
    }

    /**
     * Take the delivery off its driver and put it back to dispatch.
     *
     * $actor is null when the system does it: a driver whose app has gone
     * silent before collecting the food (report R1, bug 6).
     */
    public function reassign(Delivery $delivery, ?User $actor, string $reason): Delivery
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'reason' => [__('A reason is required to reassign a delivery.')],
            ]);
        }

        return DB::transaction(function () use ($delivery, $actor, $reason): Delivery {
            $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            /** @var DeliveryStage $from */
            $from = $delivery->stage;
            $previousDriver = $delivery->driver;

            if ($from->isTerminal()) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => DeliveryStage::Reassigned->value,
                    'allowed' => [],
                ]);
            }

            /*
             * Not once the food has left the restaurant (audit NF-035).
             *
             * A new driver would be sent to collect food that is already in
             * the first driver's bag, and the first driver would get nothing
             * for the trip. Contact the driver, or cancel the order.
             */
            if ($from->hasCustomerOrder()) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => DeliveryStage::Reassigned->value,
                    'allowed' => [],
                    'hint' => __('The driver has already collected the food. Contact the driver, or cancel the order.'),
                ]);
            }

            $actorType = $actor === null ? 'system' : 'admin';
            $this->record($delivery, $from, DeliveryStage::Reassigned, $actorType, $actor?->id, $reason);
            $this->events->deliveryStageChanged($delivery, $from->value, DeliveryStage::Reassigned->value);
            $this->domainEvents->deliveryStageChanged($delivery, $from->value, DeliveryStage::Reassigned->value, $actorType);

            /*
             * The reassigned delivery is closed and a fresh one opened, rather
             * than the driver_id being swapped on the existing row. Rewriting
             * it would erase which driver held the order and for how long -
             * exactly what an investigation into a stuck delivery needs.
             */
            $delivery->forceFill([
                'stage' => DeliveryStage::Reassigned,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ])->save();

            $this->availability->freeFromNow($previousDriver);

            // Anyone still being asked about the old delivery is released.
            DispatchOffer::where('delivery_id', $delivery->id)
                ->where('status', 'offered')
                ->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);

            $replacement = Delivery::create([
                'order_id' => $delivery->order_id,
                'stage' => DeliveryStage::OfferPending,
                'branch_h3' => $delivery->branch_h3,
                'customer_h3' => $delivery->customer_h3,
                'dropoff_grid_distance' => $delivery->dropoff_grid_distance,
                'dropoff_eta_at' => $delivery->dropoff_eta_at,
                'payout_centimes' => $delivery->payout_centimes,
                // The busy-time part of it, so the earnings breakdown still
                // shows it apart from base and distance (G-124).
                'busy_bonus_centimes' => (int) ($delivery->getAttribute('busy_bonus_centimes') ?? 0),
                // The same amount in the same currency: a dollar payout must
                // not become a franc one when the order changes hands.
                'payout_currency' => $delivery->getAttribute('payout_currency') ?? 'CDF',
            ]);
            $this->domainEvents->deliveryCreated($replacement);

            $this->audit->record(
                action: 'delivery.reassigned',
                subject: $delivery,
                actor: $actor,
                reason: $reason,
                before: ['stage' => $from->value, 'driver_id' => $previousDriver?->id],
                after: ['stage' => DeliveryStage::Reassigned->value, 'replacement_id' => $replacement->public_id],
            );

            return $replacement;
        });
    }

    /**
     * Keep the order in step with the delivery.
     *
     * The two are separate records - the kitchen owns one, the road owns the
     * other - but they describe the same job. Ordering moves its order (and
     * awards loyalty points on delivery) when told, inside this transaction
     * (tracker G-181; Orders/OrderFollowsDelivery).
     */
    private function syncOrder(Delivery $delivery, DeliveryStage $stage): void
    {
        match ($stage) {
            DeliveryStage::PickedUp => event(new DeliveryPickedUp((int) $delivery->order_id)),
            DeliveryStage::Delivered => event(new DeliveryDelivered((int) $delivery->order_id)),
            default => null,
        };
    }

    private function apply(Delivery $delivery, DeliveryStage $to): void
    {
        $delivery->stage = $to;
        // It moved again, so it no longer waits on operations (report bug 6).
        $delivery->escalated_at = null;
        $delivery->escalation_reason = null;

        match ($to) {
            DeliveryStage::PickedUp => $delivery->picked_up_at = now(),
            DeliveryStage::Delivered => $delivery->delivered_at = now(),
            default => null,
        };

        $delivery->save();
    }

    private function record(
        Delivery $delivery,
        DeliveryStage $from,
        DeliveryStage $to,
        string $actorType,
        ?int $actorId,
        ?string $reason = null,
    ): void {
        DeliveryEvent::create([
            'delivery_id' => $delivery->id,
            'from_stage' => $from->value,
            'to_stage' => $to->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            // Always a users row, whoever acted (audit NF-056).
            'actor_user_id' => match ($actorType) {
                'driver' => $actorId === null ? null : Driver::query()->whereKey($actorId)->value('user_id'),
                default => $actorId,
            },
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }
}
