<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Drivers\DriverAvailability;
use App\Application\Events\DomainEvents;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Providers\H3Index;
use App\Domain\Providers\RouteEstimator;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\DeliveryAssigned;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\DispatchOffer;
use App\Models\Driver;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Accepting and declining an offer.
 *
 * The guarantee this class owes: two drivers tapping Accept in the same
 * instant produce exactly one winner, one delivery and one assignment. That
 * guarantee does not rest on the code below being clever. It rests on a
 * partial unique index - one_accepted_offer_per_delivery - and on the
 * conditional UPDATE, which the database resolves for us. The PHP here only
 * has to read the outcome correctly and translate it into the right error.
 */
final class OfferAcceptance
{
    public function __construct(
        private readonly H3Index $h3,
        private readonly RouteEstimator $routes,
        private readonly DriverEligibility $eligibility,
        private readonly DispatchService $dispatch,
        private readonly EventBus $events,
        private readonly DomainEvents $domainEvents,
        private readonly DriverAvailability $availability,
    ) {}

    public function accept(DispatchOffer $offer, Driver $driver): Delivery
    {
        if ($offer->driver_id !== $driver->id) {
            // Not this driver's offer to take. Reported as not-found rather
            // than forbidden, so offer ids cannot be probed.
            throw DomainException::of(ErrorCode::NotFound);
        }

        try {
            return $this->claim($offer, $driver);
        } catch (UniqueConstraintViolationException) {
            /*
             * A clash the conditional update cannot see (audit G-154): the
             * same driver accepting two offers at once trips the one live
             * delivery per driver rule, or an old offer revived a delivery
             * whose order already has another. Both are "you did not get
             * this one", not a server error.
             */
            throw DomainException::of(
                $driver->fresh()?->hasActiveDelivery()
                    ? ErrorCode::DriverHasActiveDelivery
                    : ErrorCode::OfferTakenByAnotherDriver
            );
        }
    }

    private function claim(DispatchOffer $offer, Driver $driver): Delivery
    {
        return DB::transaction(function () use ($offer, $driver): Delivery {
            /*
             * Idempotency first, and by (offer, driver) rather than by request
             * body. A driver on a bad connection taps Accept, the response is
             * lost, the app retries - that must return the same delivery, not
             * a second one and not an error telling them they lost a race
             * against themselves.
             */
            $alreadyMine = DispatchOffer::whereKey($offer->id)
                ->where('status', 'accepted')
                ->where('driver_id', $driver->id)
                ->exists();

            if ($alreadyMine) {
                return $offer->delivery->fresh();
            }

            /*
             * The delivery is locked before anything else (audit G-97): the
             * same order every path takes - delivery, then order, then
             * offers and drivers. It used to be taken after the offer, while
             * a cancellation took the order and then the delivery, so the
             * two could deadlock. Drivers racing for one delivery now queue
             * here, briefly, and the loser finds the offer superseded.
             */
            $delivery = Delivery::whereKey($offer->delivery_id)->lockForUpdate()->firstOrFail();

            /*
             * The conditional update is the race.
             *
             * Exactly one concurrent caller can match status = 'offered', and
             * PostgreSQL serialises the two updates on the row. The loser sees
             * zero affected rows and never reaches the assignment below, so
             * there is no window in which both drivers believe they won.
             */
            try {
                $claimed = DispatchOffer::whereKey($offer->id)
                    ->where('status', 'offered')
                    ->where('expires_at', '>', now())
                    ->update([
                        'status' => 'accepted',
                        'responded_at' => now(),
                        'updated_at' => now(),
                    ]);
            } catch (QueryException $e) {
                /*
                 * Two drivers holding separate offers for the same delivery do
                 * not collide on a row lock - they are different rows. What
                 * stops them is the partial unique index
                 * one_accepted_offer_per_delivery: the second writer blocks on
                 * the pending index entry, and once the winner commits it
                 * fails with 23505.
                 *
                 * So a unique violation here is not an error condition. It is
                 * the concurrency control working, and it means this caller
                 * lost.
                 */
                if (($e->errorInfo[0] ?? null) === '23505') {
                    throw DomainException::of(ErrorCode::OfferTakenByAnotherDriver);
                }

                throw $e;
            }

            if ($claimed === 0) {
                throw $this->explainLoss($offer->fresh());
            }

            // Re-checked after winning, not before: eligibility can lapse in
            // the seconds an offer sits on screen - a driver goes offline, or
            // takes another job - and assigning work to someone who no longer
            // qualifies strands the order.
            //
            // A second order (grouped deliveries, G-124) is checked against the
            // delivery it joins, locked so it cannot be collected meanwhile:
            // still this driver's only one, and the food not yet picked up.
            $joining = $offer->getAttribute('grouped_with_delivery_id') === null
                ? null
                : Delivery::whereKey($offer->getAttribute('grouped_with_delivery_id'))->lockForUpdate()->first();

            if ($offer->getAttribute('grouped_with_delivery_id') !== null
                && ($joining === null || (int) $joining->getAttribute('driver_id') !== (int) $driver->getKey())) {
                throw DomainException::of(ErrorCode::OfferNoLongerEligible, ['reason' => DriverEligibility::GROUP]);
            }

            $reason = $this->eligibility->reject($driver, $delivery->order, $delivery->order->branch, $joining);

            if ($reason !== null) {
                throw DomainException::of(ErrorCode::OfferNoLongerEligible, ['reason' => $reason]);
            }

            $this->assign($delivery, $driver, $offer, $joining);

            // Everyone else's offer on this delivery is now dead. Marked
            // rather than deleted, so the dispatch history stays readable.
            $superseded = DispatchOffer::where('delivery_id', $delivery->id)
                ->whereKeyNot($offer->id)
                ->where('status', 'offered')
                ->get();

            DispatchOffer::whereIn('id', $superseded->pluck('id'))
                ->update(['status' => 'superseded', 'responded_at' => now(), 'updated_at' => now()]);

            // Tell the drivers who lost, so their phones stop counting down
            // rather than waiting for a deadline that no longer means anything.
            foreach ($superseded as $lost) {
                $this->events->offerTaken($lost->driver, $delivery);
            }

            $this->events->deliveryAssigned($delivery->fresh()->load('order.branch'));
            $this->domainEvents->deliveryAssigned($delivery);

            return $delivery->fresh();
        });
    }

    public function decline(DispatchOffer $offer, Driver $driver): void
    {
        if ($offer->driver_id !== $driver->id) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        DB::transaction(function () use ($offer, $driver): void {
            $declined = DispatchOffer::whereKey($offer->id)
                ->where('status', 'offered')
                ->update(['status' => 'declined', 'responded_at' => now(), 'updated_at' => now()]);

            if ($declined === 0) {
                throw $this->explainLoss($offer->fresh());
            }

            // Declining frees the driver immediately, so they are a candidate
            // for the next order. Their place in the waiting queue is kept:
            // resetting it to now sent a driver who had waited an hour to the
            // back for saying no once (audit G-175).
            $this->availability->freeKeepingPlace($driver);
        });

        $this->dispatch->redispatch($offer->delivery->fresh());
    }

    /**
     * Why the claim failed, derived from the offer's current state.
     *
     * The distinction matters to the driver: "someone else got it" is the
     * system working, "it expired" means they were too slow, and the app shows
     * different things for each.
     */
    private function explainLoss(DispatchOffer $offer): DomainException
    {
        if ($offer->status === 'accepted') {
            return DomainException::of(ErrorCode::OfferTakenByAnotherDriver);
        }

        if ($offer->status === 'superseded') {
            return DomainException::of(ErrorCode::OfferTakenByAnotherDriver);
        }

        if ($offer->isExpired() || $offer->status === 'expired') {
            return DomainException::of(ErrorCode::OfferExpired);
        }

        return DomainException::of(ErrorCode::OfferNoLongerEligible);
    }

    private function assign(Delivery $delivery, Driver $driver, DispatchOffer $offer, ?Delivery $joining = null): void
    {
        $from = $delivery->stage;
        $branch = $delivery->order->branch;
        $driverCell = $driver->currentLocation->h3_cell;

        $pickupDistance = $this->h3->gridDistance($driverCell, $branch->h3_cell);
        $pickup = $this->routes->estimate($driverCell, $branch->h3_cell, $driver->activeVehicle?->type->value);

        /*
         * Carried with another delivery (G-124): the free slot of the two the
         * database allows - set with the driver in one write, or the slot
         * index would see two deliveries in slot 1 - and one group id on
         * both, so the driver app, the console and the history show them
         * together.
         */
        $grouping = [];

        if ($joining !== null) {
            $group = (string) ($joining->getAttribute('group_id') ?? Str::uuid());
            $joining->forceFill(['group_id' => $group])->save();
            $grouping = [
                'driver_slot' => (int) $joining->getAttribute('driver_slot') === 2 ? 1 : 2,
                'group_id' => $group,
                'grouped_with_delivery_id' => $joining->getKey(),
            ];
        }

        $delivery->forceFill($grouping + [
            'driver_id' => $driver->id,
            'stage' => DeliveryStage::Assigned,
            'pickup_grid_distance' => $pickupDistance,
            'pickup_eta_at' => now()->addMinutes((int) ceil((float) $pickup['minutes'])),
            'assigned_at' => now(),
            // Somebody took it: no longer waiting on operations (report P3).
            'escalated_at' => null,
            'escalation_reason' => null,
        ])->save();

        // The driver is now working, so they drop out of the fairness queue.
        $this->availability->busy($driver);

        /*
         * The order moves with the assignment.
         *
         * Without this the restaurant's board would still read Ready while a
         * driver was already on their way to collect it. Ordering moves its
         * own order, in this transaction (tracker G-181).
         */
        event(new DeliveryAssigned((int) $delivery->order_id));

        DeliveryEvent::create([
            'delivery_id' => $delivery->id,
            'from_stage' => $from->value,
            'to_stage' => DeliveryStage::Assigned->value,
            'actor_type' => 'driver',
            'actor_id' => $driver->id,
            'actor_user_id' => $driver->user_id,
            'reason' => "Accepted offer {$offer->public_id}",
            'occurred_at' => now(),
        ]);
    }
}
