<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Domain\Providers\H3Index;
use App\Domain\Providers\RouteEstimator;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Orders candidate drivers. Lowest score wins.
 *
 * Deliberately deterministic: no randomness, no shuffling, no now()-dependent
 * jitter. Two runs over the same data produce the same sequence, which is what
 * makes the offer order testable and makes an admin's "why did this driver get
 * it" answerable.
 */
final class DispatchRanker
{
    public function __construct(
        private readonly H3Index $h3,
        private readonly RouteEstimator $routes,
    ) {}

    /**
     * @param  Collection<int, Driver>  $candidates
     * @return Collection<int, array{driver: Driver, score: float, pickup_distance: int, pickup_minutes: float, idle_minutes: float}>
     */
    public function rank(Collection $candidates, Order $order, Branch $branch): Collection
    {
        $weights = config('dispatch.weights');
        $prepRemaining = $this->preparationMinutesRemaining($order, $branch);

        /*
         * One reference instant for the whole run.
         *
         * Reading the clock per driver made two candidates with identical
         * idle_since differ by microseconds, so the fairness tie-break turned
         * on which one happened to be measured first. Ranking is evaluated as
         * at a single moment, which is also what makes it reproducible when an
         * operator asks why a particular driver was chosen.
         */
        $at = CarbonImmutable::now();

        return $candidates
            ->map(function (Driver $driver) use ($branch, $weights, $prepRemaining, $at): array {
                $cell = $driver->currentLocation->h3_cell;
                $distance = $this->h3->gridDistance($cell, $branch->h3_cell);

                $estimate = $this->routes->estimate(
                    $cell, $branch->h3_cell, $driver->activeVehicle?->type->value
                );
                $pickupMinutes = (float) $estimate['minutes'];

                /*
                 * The ETA term measures lateness against the kitchen, not raw
                 * speed. A driver who beats the food by ten minutes is not
                 * better than one who arrives as it is bagged - they just
                 * stand around, and their bike is out of circulation.
                 */
                $lateness = max(0.0, $pickupMinutes - $prepRemaining);

                /*
                 * Measured once, here, and carried through to the comparator.
                 *
                 * It must not be recomputed while sorting: idleMinutes() reads
                 * the clock, so a comparator that called it would produce a
                 * slightly different key on every comparison. That makes the
                 * ordering function inconsistent, and the sort's output
                 * arbitrary - which is exactly the non-determinism this class
                 * exists to avoid.
                 */
                $idleMinutes = $driver->idleMinutesAt($at);

                /*
                 * Capped, so fairness stays a tie-breaker rather than becoming
                 * the dominant term. Uncapped, a long enough wait outweighs
                 * the whole search radius and pulls a driver across the city
                 * past someone standing at the restaurant door.
                 */
                $fairnessCredit = min($idleMinutes, (float) config('dispatch.fairness_cap_minutes'));

                // Negative, so a longer wait lowers the score and lifts the
                // driver up the list.
                $score = ($weights['pickup'] * $distance)
                    + ($weights['eta'] * $lateness)
                    + ($weights['fairness'] * -$fairnessCredit);

                return [
                    'driver' => $driver,
                    'score' => round($score, 4),
                    'pickup_distance' => $distance,
                    'pickup_minutes' => $pickupMinutes,
                    'idle_minutes' => $idleMinutes,
                ];
            })
            ->sort($this->comparator(...))
            ->values();
    }

    /**
     * Ties break on grid distance, then idle time, then driver id.
     *
     * The last one is not arbitrary filler - it guarantees a total order, so
     * two candidates identical on every operational measure still come out in
     * the same sequence on every run.
     */
    private function comparator(array $a, array $b): int
    {
        // Every component is a value captured during rank(). Nothing here
        // reads the clock or the database, so the comparison is consistent for
        // the whole sort and identical across runs.
        return [$a['score'], $a['pickup_distance'], -$a['idle_minutes'], $a['driver']->id]
            <=> [$b['score'], $b['pickup_distance'], -$b['idle_minutes'], $b['driver']->id];
    }

    /**
     * How much longer the kitchen needs. Zero once the order is ready.
     */
    private function preparationMinutesRemaining(Order $order, Branch $branch): float
    {
        if ($order->ready_at !== null) {
            return 0.0;
        }

        $elapsed = $order->accepted_at === null
            ? 0.0
            : (float) $order->accepted_at->diffInMinutes(now());

        return max(0.0, (float) $branch->effectivePreparationMinutes() - $elapsed);
    }
}
