<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Cities\CityDemand;
use App\Domain\Providers\H3Index;
use App\Models\Branch;
use App\Models\Delivery;
use Illuminate\Support\Facades\Cache;

/**
 * Where drivers are needed (enterprise gaps B2): the demand map in the
 * driver app.
 *
 * Counted from where orders are COLLECTED - the restaurants' hexagons -
 * never from where customers live: a driver wants to wait near the
 * kitchens, and nothing about a customer goes into it. Per hexagon of
 * `dispatch.heatmap.resolution` (about a neighbourhood):
 *
 *  - now: deliveries started in the last `recent_minutes`;
 *  - usually: the same hour on the same weekday, averaged over the last
 *    `history_weeks` weeks, for a quiet moment before a usual rush.
 *
 * A hexagon is left out unless it counts at least `min_orders` orders, now
 * or over those weeks, so no single order or quiet restaurant can be picked
 * out. The answer is a level (1 some, 2 busy, 3 very busy), not counts.
 * Worked out once per city every `refresh_seconds` and kept in the cache;
 * every driver of the city gets the same answer.
 */
final class DemandHeatmap
{
    private const KEY = 'driver-heatmap:';

    public function __construct(
        private readonly H3Index $h3,
        private readonly CityDemand $demand,
    ) {}

    /**
     * @return array{generated_at: string, refresh_seconds: int, resolution: int, radius_m: int, waiting_orders: ?int, cells: list<array{cell: string, lat: float, lng: float, level: int, now: bool}>}
     */
    public function forCity(int $cityId): array
    {
        $refresh = max(60, (int) config('dispatch.heatmap.refresh_seconds', 180));

        /** @var array{generated_at: string, refresh_seconds: int, resolution: int, radius_m: int, cells: list<array{cell: string, lat: float, lng: float, level: int, now: bool}>} $map */
        $map = Cache::remember(self::KEY.$cityId, $refresh, fn (): array => $this->build($cityId, $refresh));

        // Orders waiting for a driver in the whole city, measured every
        // minute by dispatch. Null when no fresh reading.
        $map['waiting_orders'] = $this->demand->latest($cityId)['waiting'] ?? null;

        return $map;
    }

    public function forget(int $cityId): void
    {
        Cache::forget(self::KEY.$cityId);
    }

    /**
     * @return array{generated_at: string, refresh_seconds: int, resolution: int, radius_m: int, cells: list<array{cell: string, lat: float, lng: float, level: int, now: bool}>}
     */
    private function build(int $cityId, int $refresh): array
    {
        $resolution = min(9, max(5, (int) config('dispatch.heatmap.resolution', 7)));
        $recentMinutes = max(15, (int) config('dispatch.heatmap.recent_minutes', 60));
        $weeks = max(1, (int) config('dispatch.heatmap.history_weeks', 4));
        $minimum = max(1, (int) config('dispatch.heatmap.min_orders', 3));
        $now = now();

        // The restaurants' cells in this city: deliveries carry their
        // branch's cell, so the city is found without reading orders.
        $cityCells = Branch::query()->where('city_id', $cityId)->select('h3_cell');

        // One pass: the recent window, and the same window 1..N weeks ago.
        $windows = ['created_at >= ?'];
        $bindings = [$now->copy()->subMinutes($recentMinutes)];
        $history = [];
        for ($week = 1; $week <= $weeks; $week++) {
            $from = $now->copy()->subWeeks($week);
            $history[] = '(created_at >= ? and created_at < ?)';
            $bindings[] = $from;
            $bindings[] = $from->copy()->addMinutes($recentMinutes);
        }

        $rows = Delivery::query()
            ->whereIn('branch_h3', $cityCells)
            ->where('created_at', '>=', $now->copy()->subWeeks($weeks))
            // Each order once, however many times it was reassigned.
            ->selectRaw(
                'branch_h3, count(distinct order_id) filter (where '.$windows[0].') as recent, '
                .'count(distinct order_id) filter (where '.implode(' or ', $history).') as past',
                $bindings,
            )
            ->groupBy('branch_h3')
            ->get();

        // Restaurant cells into the coarser neighbourhood hexagons.
        $cells = [];
        foreach ($rows as $row) {
            [$lat, $lng] = $this->h3->cellToLatLng((string) $row->getAttribute('branch_h3'));
            $cell = $this->h3->latLngToCell((float) $lat, (float) $lng, $resolution);
            $cells[$cell] ??= ['recent' => 0, 'past' => 0];
            $cells[$cell]['recent'] += (int) $row->getAttribute('recent');
            $cells[$cell]['past'] += (int) $row->getAttribute('past');
        }

        $shown = [];
        foreach ($cells as $cell => $count) {
            if ($count['recent'] < $minimum && $count['past'] < $minimum) {
                continue;
            }

            // A count under the minimum is not used at all, not even to
            // rank: only the hexagon's usual level then speaks for it.
            $busyNow = $count['recent'] >= $minimum;
            $usual = $count['past'] >= $minimum ? $count['past'] / $weeks : 0.0;
            $shown[$cell] = ['score' => max($busyNow ? (float) $count['recent'] : 0.0, $usual), 'now' => $busyNow];
        }

        $top = $shown === [] ? 0.0 : max(array_column($shown, 'score'));
        $out = [];
        foreach ($shown as $cell => $s) {
            [$lat, $lng] = $this->h3->cellToLatLng((string) $cell);
            $share = $top > 0 ? $s['score'] / $top : 0;
            $out[] = [
                'cell' => (string) $cell,
                'lat' => round((float) $lat, 5),
                'lng' => round((float) $lng, 5),
                // Relative to the busiest hexagon of the city right now.
                'level' => $share >= 0.66 ? 3 : ($share >= 0.33 ? 2 : 1),
                // Busy now, rather than only usually at this hour.
                'now' => $s['now'],
            ];
        }

        usort($out, fn (array $a, array $b): int => [$b['level'], $a['cell']] <=> [$a['level'], $b['cell']]);

        return [
            'generated_at' => $now->toIso8601String(),
            'refresh_seconds' => $refresh,
            'resolution' => $resolution,
            // A circle of this radius covers about one hexagon on the map.
            'radius_m' => (int) round($this->h3->averageEdgeKm($resolution) * 1000),
            'cells' => $out,
        ];
    }
}
