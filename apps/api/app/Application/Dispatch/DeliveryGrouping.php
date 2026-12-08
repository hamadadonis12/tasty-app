<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Features\FeatureFlags;
use App\Domain\Providers\H3Index;
use App\Domain\Providers\RouteEstimator;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;

/**
 * Grouped deliveries (tracker G-124, #59).
 *
 * A driver on the way to a restaurant can carry a second order from the same
 * branch - or one at most `dispatch.grouping.max_branch_rings` away - when
 * both customers are in the same direction and the first customer waits at
 * most `dispatch.grouping.max_extra_minutes` longer. Fewer trips at the busy
 * hours, and more per trip for the driver.
 *
 * Each order keeps its own delivery, hand-over code and tracking. The offer
 * names the delivery it would join, and acceptance checks again that it is
 * still possible (OfferAcceptance). The database allows at most two live
 * deliveries per driver, one per slot, so a race can never add a third.
 *
 * Off unless the "grouped-deliveries" feature is switched on for the
 * branch's city.
 *
 * The route assumed: driver -> first branch -> second branch -> first
 * customer -> second customer. The first customer's extra wait is the
 * detour through the second branch plus a fixed handling time.
 */
final class DeliveryGrouping
{
    public const FEATURE = 'grouped-deliveries';

    public function __construct(
        private readonly H3Index $h3,
        private readonly RouteEstimator $routes,
        private readonly DriverEligibility $eligibility,
        private readonly FeatureFlags $features,
    ) {}

    public function enabledFor(Branch $branch): bool
    {
        $cityId = $branch->getAttribute('city_id');

        return $this->features->activeInCity(self::FEATURE, $cityId === null ? null : (int) $cityId);
    }

    /**
     * The best driver to add this delivery to: the smallest extra wait for
     * the first customer, then the lowest driver id. Null when grouping is
     * off or nobody fits.
     *
     * @return array{driver: Driver, host: Delivery, extra_minutes: int}|null
     */
    public function bestHost(Delivery $delivery): ?array
    {
        $order = $delivery->order;
        $branch = $order?->branch;

        if ($order === null || $branch === null || ! $this->enabledFor($branch)) {
            return null;
        }

        if ($delivery->getAttribute('driver_id') !== null || $delivery->getAttribute('customer_h3') === null) {
            return null;
        }

        $nearby = $this->h3->gridDisk((string) $branch->h3_cell, max(0, (int) config('dispatch.grouping.max_branch_rings', 1)));

        $hosts = Delivery::query()
            ->whereNotNull('driver_id')
            ->whereIn('stage', Delivery::BEFORE_PICKUP)
            ->whereNull('group_id')
            ->whereKeyNot($delivery->getKey())
            ->whereIn('branch_h3', $nearby)
            ->with(['driver.user', 'driver.activeVehicle', 'driver.currentLocation', 'order.branch'])
            ->orderBy('driver_id')
            ->get();

        $best = null;

        foreach ($hosts as $host) {
            $driver = $host->driver;

            if (! $driver instanceof Driver) {
                continue;
            }

            if ($this->eligibility->reject($driver, $order, $branch, joining: $host) !== null) {
                continue;
            }

            $extra = $this->extraMinutes($host, $delivery);

            if ($extra === null || $extra > (int) config('dispatch.grouping.max_extra_minutes', 8)) {
                continue;
            }

            if ($best === null || $extra < $best['extra_minutes']) {
                $best = ['driver' => $driver, 'host' => $host, 'extra_minutes' => $extra];
            }
        }

        return $best;
    }

    /**
     * How much longer the host's customer waits if $joining is collected on
     * the way, in whole minutes; null when the two go different ways.
     */
    public function extraMinutes(Delivery $host, Delivery $joining): ?int
    {
        $firstBranch = (string) $host->getAttribute('branch_h3');
        $firstCustomer = (string) $host->getAttribute('customer_h3');
        $secondBranch = (string) $joining->getAttribute('branch_h3');
        $secondCustomer = (string) $joining->getAttribute('customer_h3');

        if ($firstBranch === '' || $firstCustomer === '' || $secondBranch === '' || $secondCustomer === '') {
            return null;
        }

        if (! $this->sameDirection($secondBranch, $firstCustomer, $secondCustomer)) {
            return null;
        }

        $direct = (float) $this->routes->estimate($firstBranch, $firstCustomer)['minutes'];
        $via = ($firstBranch === $secondBranch ? 0.0 : (float) $this->routes->estimate($firstBranch, $secondBranch)['minutes'])
            + (float) $this->routes->estimate($secondBranch, $firstCustomer)['minutes']
            + (int) config('dispatch.grouping.handling_minutes', 2);

        return (int) max(0, ceil($via - $direct));
    }

    /**
     * Whether both drop-offs lie the same way from the second branch, within
     * `max_bearing_degrees`. A drop-off in the branch's own cell goes with
     * anything.
     */
    public function sameDirection(string $from, string $a, string $b): bool
    {
        if ($a === $from || $b === $from || $a === $b) {
            return true;
        }

        $difference = abs($this->bearing($from, $a) - $this->bearing($from, $b));
        $difference = $difference > 180 ? 360 - $difference : $difference;

        return $difference <= (int) config('dispatch.grouping.max_bearing_degrees', 45);
    }

    /** Compass bearing from one cell's centre to another's, 0-360 degrees. */
    private function bearing(string $from, string $to): float
    {
        [$lat1, $lng1] = $this->h3->cellToLatLng($from);
        [$lat2, $lng2] = $this->h3->cellToLatLng($to);

        $phi1 = deg2rad((float) $lat1);
        $phi2 = deg2rad((float) $lat2);
        $lambda = deg2rad((float) $lng2 - (float) $lng1);

        $y = sin($lambda) * cos($phi2);
        $x = cos($phi1) * sin($phi2) - sin($phi1) * cos($phi2) * cos($lambda);

        return fmod(rad2deg(atan2($y, $x)) + 360, 360);
    }
}
