<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Earnings\PayoutRates;
use App\Application\Events\DomainEvents;
use App\Application\Money\ExchangeRates;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Providers\H3Index;
use App\Domain\Providers\RouteEstimator;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\Delivery;
use App\Models\DispatchAttempt;
use App\Models\DispatchAttemptRejection;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds drivers for an order and offers them the work.
 *
 * This is the only place an offer is created. There is no endpoint, command or
 * client-callable path that lets a driver create or assign one to themselves -
 * which is the point of section 7 of the brief, and the reason the old Driver
 * app's _triggerSimulatedOffer was deleted rather than ported.
 */
final class DispatchService
{
    public function __construct(
        private readonly H3Index $h3,
        private readonly DriverEligibility $eligibility,
        private readonly DispatchRanker $ranker,
        private readonly RouteEstimator $routes,
        private readonly EventBus $events,
        private readonly PayoutRates $payouts,
    ) {}

    /**
     * Create the delivery if needed, find candidates, and offer to the best.
     */
    public function dispatch(Order $order): Delivery
    {
        $branch = $order->branch;
        $delivery = $this->deliveryFor($order);

        $resolution = (int) config('dispatch.h3.resolution');
        $maxRing = (int) config('dispatch.max_ring');
        $minCandidates = (int) config('dispatch.min_candidates');

        /** @var Collection<int, Driver> $candidates */
        $candidates = collect();
        $rejections = [];
        $ring = 0;
        $seen = [];

        /*
         * Expand outward from the branch, not the customer. Pickup is what
         * decides who can realistically take the job; the dropoff leg affects
         * payout and zone validation, not who gets asked.
         */
        for (; $ring <= $maxRing; $ring++) {
            $cells = $this->h3->gridDisk($branch->h3_cell, $ring);

            foreach ($this->driversInCells($cells, $seen) as $driver) {
                $seen[] = $driver->id;
                $reason = $this->eligibility->reject($driver, $order, $branch);

                if ($reason === null) {
                    $candidates->push($driver);
                } else {
                    $rejections[$driver->id] = $reason;
                }
            }

            if ($candidates->count() >= $minCandidates) {
                break;
            }
        }

        $ring = min($ring, $maxRing);

        $attempt = DispatchAttempt::create([
            'delivery_id' => $delivery->id,
            'ring_reached' => $ring,
            'candidates_found' => $candidates->count(),
            'outcome' => $candidates->isEmpty() ? 'no_drivers_available' : 'offered',
            'occurred_at' => now(),
        ]);

        foreach ($rejections as $driverId => $reason) {
            DispatchAttemptRejection::create([
                'dispatch_attempt_id' => $attempt->id,
                'driver_id' => $driverId,
                'reason' => $reason,
            ]);
        }

        // A driver already heading to this branch may take it too (G-124),
        // alongside the free drivers asked below: the first to accept wins.
        $this->offerGrouped($delivery);

        if ($candidates->isEmpty()) {
            return $delivery->fresh();
        }

        $ranked = $this->ranker->rank($candidates, $order, $branch);
        $this->offerToTop($delivery, $ranked);

        return $delivery->fresh();
    }

    /**
     * Offer to the best N candidates at once.
     *
     * With broadcast_count at 1 this is sequential best-first offering, which
     * is the fairer default - a driver is not asked to race. Above 1 the offer
     * goes out to several drivers and the first to accept wins, which is what
     * an operator wants at peak when a sequential walk would waste 45 seconds
     * per declining driver.
     *
     * Either way exactly one acceptance can succeed; that is guaranteed by the
     * database, not by this count.
     *
     * @return array<int, DispatchOffer>
     */
    public function offerToTop(Delivery $delivery, Collection $ranked, ?int $count = null): array
    {
        $count = $count ?? (int) config('dispatch.broadcast_count', 1);
        $offers = [];

        foreach ($ranked as $index => $entry) {
            if (count($offers) >= $count) {
                break;
            }

            $offer = $this->offerToDriver($delivery, $entry, $index);

            if ($offer !== null) {
                $offers[] = $offer;
            }
        }

        return $offers;
    }

    /**
     * Offer to the top-ranked driver who does not already hold an open offer
     * for this delivery.
     */
    public function offerTo(Delivery $delivery, Collection $ranked): ?DispatchOffer
    {
        foreach ($ranked as $index => $entry) {
            $offer = $this->offerToDriver($delivery, $entry, $index);

            if ($offer !== null) {
                return $offer;
            }
        }

        return null;
    }

    /**
     * Offer this delivery to the driver it fits best as a second order
     * (grouped deliveries, tracker G-124), when the city has them switched on.
     */
    public function offerGrouped(Delivery $delivery): ?DispatchOffer
    {
        $best = app(DeliveryGrouping::class)->bestHost($delivery);

        if ($best === null) {
            return null;
        }

        return $this->offerToDriver($delivery, [
            'driver' => $best['driver'],
            'score' => null,
            'grouped_with' => $best['host'],
            'extra_minutes' => $best['extra_minutes'],
        ], 0);
    }

    private function offerToDriver(Delivery $delivery, array $entry, int $index): ?DispatchOffer
    {
        $driver = $entry['driver'];

        if (! $this->mayBeOffered($delivery, $driver->id)) {
            return null;
        }

        try {
            $offer = DB::transaction(function () use ($delivery, $driver, $entry, $index): ?DispatchOffer {
                /*
                 * The driver row is locked and the rule checked again inside
                 * (audit G-152): two sweeps, or a sweep and the dispatch job,
                 * could otherwise both pass the check above and send the same
                 * driver two offers.
                 */
                Driver::whereKey($driver->id)->lockForUpdate()->first();

                // An offer of theirs that lapsed but has not been swept yet
                // is closed now, so it does not hold the one open slot.
                DispatchOffer::where('driver_id', $driver->id)
                    ->where('status', 'offered')
                    ->where('expires_at', '<=', now())
                    ->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);

                if (! $this->mayBeOffered($delivery, $driver->id)) {
                    return null;
                }

                return DispatchOffer::create([
                    'delivery_id' => $delivery->id,
                    'driver_id' => $driver->id,
                    'status' => 'offered',
                    'rank' => $index + 1,
                    'score' => $entry['score'],
                    /*
                     * The deadline is set here and sent to the app as an absolute
                     * instant. The phone renders a countdown from it; there is no path
                     * by which it can extend, refresh or reinterpret it.
                     */
                    'expires_at' => now()->addSeconds((int) config('dispatch.offer_ttl_seconds')),
                    'offered_at' => now(),
                    // A second order for a driver already on their way (G-124).
                    'grouped_with_delivery_id' => isset($entry['grouped_with']) ? $entry['grouped_with']->getKey() : null,
                    'group_extra_minutes' => $entry['extra_minutes'] ?? null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Another dispatch gave this driver an offer in the same instant.
            return null;
        }

        if ($offer === null) {
            return null;
        }

        $this->events->offerCreated($driver, $delivery);

        return $offer;
    }

    /**
     * Whether this driver may be offered this delivery now.
     *
     * Never while they hold an open offer for it, never after they declined
     * it (or took it). After a missed offer, yes - but only once the cooldown
     * in config/dispatch.php has passed since the last miss, and only up to
     * its limit of turns, so a phone that is switched off is not offered the
     * same order for ever.
     */
    private function mayBeOffered(Delivery $delivery, int $driverId): bool
    {
        $offers = fn () => DispatchOffer::query()
            ->where('delivery_id', $delivery->id)
            ->where('driver_id', $driverId);

        if ($offers()->whereIn('status', ['declined', 'accepted', 'offered'])->exists()) {
            return false;
        }

        /*
         * Someone already being asked about another order is busy (audit
         * NF-033). Otherwise the closest driver was the only person asked
         * about several orders at once; they could take one, and the rest
         * waited out the whole deadline before anyone else was asked.
         */
        $askedElsewhere = DispatchOffer::query()
            ->where('driver_id', $driverId)
            ->where('delivery_id', '!=', $delivery->id)
            ->where('status', 'offered')
            ->where('expires_at', '>', now())
            ->exists();

        if ($askedElsewhere) {
            return false;
        }

        // A driver taken off this order by an administrator is not offered
        // the replacement delivery (audit G-153).
        $removed = Delivery::where('order_id', $delivery->order_id)
            ->where('id', '!=', $delivery->id)
            ->where('stage', DeliveryStage::Reassigned->value)
            ->where('driver_id', $driverId)
            ->exists();

        if ($removed) {
            return false;
        }

        $missed = $offers()->where('status', 'expired')->count();

        if ($missed === 0) {
            return true;
        }

        if ($missed >= (int) config('dispatch.expired_retry_max_turns')) {
            return false;
        }

        $lastMiss = $offers()->where('status', 'expired')->max('expires_at');

        return $lastMiss !== null
            && Carbon::parse($lastMiss)->lte(now()->subSeconds((int) config('dispatch.expired_retry_after_seconds')));
    }

    /**
     * Re-offer after a decline or expiry: someone who has not had a turn, or
     * someone whose missed offer has earned a second chance.
     */
    public function redispatch(Delivery $delivery): ?DispatchOffer
    {
        $order = $delivery->order;
        $branch = $order->branch;

        $candidates = $this->candidatesFor($order, $branch);
        $grouped = $this->offerGrouped($delivery);

        if ($candidates->isEmpty()) {
            return $grouped;
        }

        /*
         * As many drivers as a first dispatch asks (audit G-175): re-dispatch
         * used to ask exactly one, whatever dispatch.broadcast_count said, so
         * a declined order crawled through drivers one at a time.
         */
        return $this->offerToTop($delivery, $this->ranker->rank($candidates, $order, $branch))[0] ?? $grouped;
    }

    /**
     * Operations chose the driver (close-out: live operations map).
     *
     * The driver still gets an offer and must accept it - nobody is given an
     * order without saying yes - but it goes to this driver alone, ahead of
     * the ranking. The same rules apply as for any offer: the driver must be
     * eligible for this order (online, approved, a vehicle the order allows,
     * not carrying too much), not already asked about another order, and not
     * one an administrator took off this order before.
     *
     * Returns the offer, or the reason it could not be made.
     *
     * @return array{offer: ?DispatchOffer, refused: ?string}
     */
    public function offerToChosenDriver(Delivery $delivery, Driver $driver): array
    {
        $delivery->loadMissing('order.branch');

        if ($delivery->stage !== DeliveryStage::OfferPending) {
            return ['offer' => null, 'refused' => 'not_waiting_for_a_driver'];
        }

        $reason = $this->eligibility->rejectFor($driver, $delivery);
        if ($reason !== null) {
            return ['offer' => null, 'refused' => $reason];
        }

        $offer = $this->offerToDriver($delivery, ['driver' => $driver, 'score' => 0.0], 0);

        return $offer === null ? ['offer' => null, 'refused' => 'busy_or_already_asked'] : ['offer' => $offer, 'refused' => null];
    }

    /** @return Collection<int, Driver> */
    public function candidatesFor(Order $order, $branch): Collection
    {
        $maxRing = (int) config('dispatch.max_ring');
        $minCandidates = (int) config('dispatch.min_candidates');

        $candidates = collect();
        $seen = [];

        for ($ring = 0; $ring <= $maxRing; $ring++) {
            foreach ($this->driversInCells($this->h3->gridDisk($branch->h3_cell, $ring), $seen, onlyReady: true) as $driver) {
                $seen[] = $driver->id;

                if ($this->eligibility->isEligible($driver, $order, $branch)) {
                    $candidates->push($driver);
                }
            }

            if ($candidates->count() >= $minCandidates) {
                break;
            }
        }

        return $candidates;
    }

    /**
     * Drivers whose latest fix sits in one of these cells.
     *
     * Joined against drivers.current_location_id rather than scanning the
     * location history, so this stays one indexed lookup however long a driver
     * has been on shift.
     *
     * @return Collection<int, Driver>
     */
    private function driversInCells(array $cells, array $exclude, bool $onlyReady = false): Collection
    {
        /*
         * Narrowed in the database (audit NF-041). Every driver whose last
         * position ever fell here used to be loaded - including drivers off
         * for weeks - with several lookups each, on every dispatch and sweep.
         *
         * Re-offers only need drivers online with a fresh position. The first
         * dispatch also keeps drivers seen in the last day, so the operator's
         * "why nobody was asked" still shows who was nearby but offline.
         */
        return Driver::query()
            ->join('driver_locations', 'drivers.current_location_id', '=', 'driver_locations.id')
            ->whereIn('driver_locations.h3_cell', $cells)
            ->when($onlyReady, fn ($q) => $q
                ->where('drivers.availability', 'online')
                ->where('driver_locations.recorded_at', '>', now()->subSeconds((int) config('dispatch.location_ttl_seconds'))))
            ->when(! $onlyReady, fn ($q) => $q
                ->where('driver_locations.recorded_at', '>', now()->subDay()))
            ->when($exclude !== [], fn ($q) => $q->whereNotIn('drivers.id', $exclude))
            ->select('drivers.*')
            ->with(['user', 'activeVehicle', 'currentLocation'])
            ->orderBy('drivers.id')
            ->get();
    }

    private function deliveryFor(Order $order): Delivery
    {
        $existing = $order->delivery;

        if ($existing !== null) {
            return $existing;
        }

        $branch = $order->branch;
        // The address as it was when the order was placed (audit G-136).
        $dropoff = $order->dropoff();
        $customerCell = $this->h3->latLngToCell(
            (float) $dropoff['lat'],
            (float) $dropoff['lng'],
            (int) config('dispatch.h3.resolution'),
        );

        $pickupToDropoff = $this->h3->gridDistance($branch->h3_cell, $customerCell);
        $dropoff = $this->routes->estimate($branch->h3_cell, $customerCell);

        /*
         * Paid in the order's currency (audit NF-050): the franc rates
         * converted at today's exchange rate, or francs when no rate has been
         * entered. The amount and its currency are kept together.
         */
        $payout = $this->payouts->forDistance(
            $pickupToDropoff,
            Currency::tryFrom((string) ($order->getAttribute('currency') ?? '')) ?? Currency::CDF,
            now(),
        );

        $busyBonus = $this->busyBonus($order, $payout->currency);

        try {
            // Its own savepoint, so a lost race does not poison an outer
            // transaction.
            return DB::transaction(function () use ($order, $branch, $customerCell, $pickupToDropoff, $dropoff, $payout, $busyBonus): Delivery {
                $delivery = Delivery::create([
                    'order_id' => $order->id,
                    'stage' => DeliveryStage::OfferPending,
                    'branch_h3' => $branch->h3_cell,
                    'customer_h3' => $customerCell,
                    'dropoff_grid_distance' => $pickupToDropoff,
                    'dropoff_eta_at' => self::arrivalTarget($order, (float) $dropoff['minutes']),
                    'payout_centimes' => $payout->minor + $busyBonus,
                    'payout_currency' => $payout->currency->value,
                    'busy_bonus_centimes' => $busyBonus,
                ]);

                // In the same savepoint: a lost race takes its event with it.
                app(DomainEvents::class)->deliveryCreated($delivery);

                return $delivery;
            });
        } catch (UniqueConstraintViolationException $e) {
            /*
             * Admin dispatch and the background job ran at the same moment
             * (audit G-154). One live delivery per order is the rule; the
             * loser uses the winner's delivery instead of answering 500.
             */
            $winner = Delivery::where('order_id', $order->id)
                ->whereNotIn('stage', [
                    DeliveryStage::Delivered->value,
                    DeliveryStage::Cancelled->value,
                    DeliveryStage::Reassigned->value,
                ])
                ->first();

            if ($winner === null) {
                throw $e;
            }

            return $winner;
        }
    }

    /**
     * When the food should reach the customer: one estimate everywhere
     * (staging report P5, D4).
     *
     * This used to be now plus the ride from the restaurant to the door
     * alone - one minute when both sit in the same map cell - so admin
     * showed a drop-off one minute after ordering, and the driver's offer
     * said "Arrive by" the current time, while the customer had been
     * promised 09:50 to 10:05. Now: the arrival the customer was promised
     * (KitchenEstimate) while it can still be met; otherwise the time to
     * find a driver and reach the restaurant (the same buffer orders for
     * later are planned with) plus the ride.
     */
    public static function arrivalTarget(Order $order, float $rideMinutes): CarbonInterface
    {
        $buffer = max(0, (int) config('orders.scheduling.dispatch_buffer_minutes', 10));
        $earliest = now()->addMinutes($buffer + (int) ceil(max(0.0, $rideMinutes)));
        $promised = $order->getAttribute('estimated_arrival_at');

        return $promised instanceof CarbonInterface && $promised->gt($earliest)
            ? $promised->copy()
            : $earliest;
    }

    /**
     * The driver's part of the busy-time fee the customer paid (tracker
     * G-124), in the payout's currency.
     *
     * The order keeps the share in its own currency. A payout that stayed in
     * francs for want of an exchange rate gets the share converted; with no
     * rate either way the bonus is left out rather than paid in the wrong
     * money, and the order still shows what was owed.
     */
    private function busyBonus(Order $order, Currency $payoutCurrency): int
    {
        $share = (int) ($order->getAttribute('busy_fee_driver_share_centimes') ?? 0);

        if ($share <= 0) {
            return 0;
        }

        $orderCurrency = Currency::tryFrom((string) ($order->getAttribute('currency') ?? '')) ?? Currency::CDF;

        if ($orderCurrency === $payoutCurrency) {
            return $share;
        }

        try {
            return app(ExchangeRates::class)->convert(Money::of($share, $orderCurrency), $payoutCurrency)->minor;
        } catch (DomainException) {
            return 0;
        }
    }
}
