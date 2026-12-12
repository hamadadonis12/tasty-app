<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Cities\CityDirectory;
use App\Application\Promotions\ExploreRanking;
use App\Application\Restaurants\BranchSchedule;
use App\Application\Restaurants\BranchState;
use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Providers\H3Index;
use App\Domain\Providers\RouteEstimator;
use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Branch;
use Illuminate\Support\Collection;

/**
 * Which restaurants can actually deliver to a given point.
 *
 * The whole question is answered here, server-side, from coordinates the
 * client sends. The app never decides what is serviceable: a client that could
 * would be one bug away from letting someone order food nobody can bring them,
 * and the disappointment lands on a courier standing in the wrong commune.
 *
 * Coverage comes first and everything else after it. A promoted restaurant
 * that cannot reach the address is not a promoted result - it is not a result.
 */
final class ServiceabilityService
{
    public function __construct(
        private readonly H3Index $h3,
        private readonly BranchSchedule $schedule,
        private readonly ExploreRanking $ranking,
        private readonly RouteEstimator $routes,
        private readonly BranchState $state,
    ) {}

    /**
     * Turn a coordinate into the cell everything else is decided by.
     */
    public function cellFor(float $lat, float $lng): string
    {
        return $this->h3->latLngToCell($lat, $lng, (int) config('dispatch.h3.resolution'));
    }

    /**
     * Branches that cover this point, ordered for Explore.
     *
     * @return Collection<int, array{branch: Branch, promoted: bool, priority: ?int, is_open: bool, next_opening_at: ?string, state: array{code: string, opens_at: ?string, extra_minutes: ?int}, orderable: bool, eta: array{minutes: float, estimator: string, simulated: bool}}>
     */
    public function serviceableBranches(float $lat, float $lng, ?PromotionPlacement $placement = null): Collection
    {
        $cell = $this->cellFor($lat, $lng);

        // Discovery is scoped to the city the point is in (audit G-117).
        $cityId = (int) app(CityDirectory::class)->forCell($cell)->getKey();

        /*
         * Covering branches, found by the cell rather than by distance.
         *
         * A zone is a set of cells an operator drew, so "does this zone reach
         * that address" is an indexed equality match on one cell - not a
         * radius, which would cheerfully cross a river with no bridge.
         */
        $covering = Branch::query()
            ->where('status', 'active')
            ->where('city_id', $cityId)
            ->whereHas('restaurant', fn ($q) => $q->where('status', RestaurantStatus::Active))
            ->whereHas('deliveryZone', fn ($q) => $q->where('active', true)
                ->whereHas('cells', fn ($c) => $c->where('h3_cell', $cell)))
            ->with(['restaurant', 'deliveryZone'])
            ->get();

        /*
         * Branches with no zone at all serve everywhere.
         *
         * That is the demo's state and a reasonable default for a single-city
         * operation - a restaurant that has not been zoned yet should not be
         * invisible. An operator drawing a zone is opting into a restriction.
         */
        $unzoned = Branch::query()
            ->where('status', 'active')
            ->where('city_id', $cityId)
            ->whereNull('delivery_zone_id')
            ->whereHas('restaurant', fn ($q) => $q->where('status', RestaurantStatus::Active))
            ->with(['restaurant', 'deliveryZone'])
            ->get()
            // ...but only nearby (audit NF-025).
            ->filter(fn (Branch $branch): bool => $this->withinUnzonedReach($branch, $cell))
            ->values();

        $branches = $covering->concat($unzoned)->unique('id')->values();

        if ($branches->isEmpty()) {
            return collect();
        }

        // Ranking runs only over what is already serviceable, so a promotion
        // cannot pull an unreachable restaurant into the results.
        $ordered = $this->ranking->order(
            new \Illuminate\Database\Eloquent\Collection($branches->all()),
            $placement ?? PromotionPlacement::ExploreFeatured,
            $cell,
        );

        return $ordered->map(function (array $row) use ($cell): array {
            $branch = $row['branch'];
            // The listing is about delivering here: the delivery hours
            // (restaurant ops, item 1), which are the general hours unless
            // the branch set delivery hours of its own.
            $isOpen = $this->schedule->isOpen($branch, channel: 'delivery');
            $nextOpening = $isOpen ? null : $this->schedule->nextOpeningAt($branch, channel: 'delivery');
            $estimate = $this->routes->estimate($branch->h3_cell, $cell);

            return [
                'branch' => $branch,
                'promoted' => $row['promoted'],
                'priority' => $row['priority'],
                'is_open' => $isOpen,
                'next_opening_at' => $nextOpening?->toIso8601String(),
                // One plain state for the app's labels (customer app audit
                // P0 item 1): open, busy, paused, closed, closed_today.
                'state' => $this->state->describe($branch, $isOpen, $nextOpening, channel: 'delivery'),
                // Orderable is coverage *and* open *and* the restaurant being
                // active - all three, decided here rather than in three places.
                'orderable' => $isOpen && $row['orderable'],
                'eta' => [
                    'minutes' => $estimate['minutes'] + $branch->effectivePreparationMinutes(),
                    'estimator' => $estimate['estimator'],
                    // Never presented as a road-routing time.
                    'simulated' => $estimate['simulated'],
                ],
            ];
        });
    }

    /**
     * Whether one branch can deliver to a point.
     *
     * Used when a cart already exists and the customer changes address - the
     * question then is not "what can I order" but "can this specific kitchen
     * still reach me".
     */
    public function branchCovers(Branch $branch, float $lat, float $lng): bool
    {
        if ($branch->status !== 'active' || ! $branch->restaurant->status->isOrderable()) {
            return false;
        }

        $zone = $branch->deliveryZone;

        if ($zone === null) {
            return $this->withinUnzonedReach($branch, $this->cellFor($lat, $lng));
        }

        // A switched-off zone delivers nowhere, matching the restaurant list
        // (it used to mean "deliver everywhere" here; audit G-141).
        if (! $zone->active) {
            return false;
        }

        return $zone->covers($this->cellFor($lat, $lng));
    }

    /**
     * A plain answer for the app's location picker.
     *
     * @return array{serviceable: bool, h3_cell: string, branch_count: int}
     */
    public function check(float $lat, float $lng): array
    {
        $branches = $this->serviceableBranches($lat, $lng);

        return [
            'serviceable' => $branches->isNotEmpty(),
            'h3_cell' => $this->cellFor($lat, $lng),
            'branch_count' => $branches->count(),
            'open_now' => $branches->where('is_open', true)->count(),
        ];
    }

    /**
     * An unzoned branch delivers only within a set distance (audit NF-025).
     */
    private function withinUnzonedReach(Branch $branch, string $cell): bool
    {
        try {
            return $this->h3->gridDistance($branch->h3_cell, $cell) <= (int) config('orders.unzoned_max_rings');
        } catch (\Throwable) {
            // Too far apart for H3 to measure is too far to deliver.
            return false;
        }
    }
}
