<?php

declare(strict_types=1);

namespace App\Application\Zones;

use App\Domain\Providers\H3Index;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;

/**
 * Turns a drawn shape into the H3 cells a zone is served from (enterprise
 * gaps A4).
 *
 * The same cells as everything else uses: the configured resolution
 * (dispatch.h3.resolution) and the H3 library behind H3Index, as
 * `php artisan h3:recompute` (RecomputeH3Cells) does for branches and
 * addresses. A cell belongs to the zone when its centre is inside the shape -
 * H3's own rule for filling a polygon - so a zone's edge follows the drawn
 * line to within half a cell (about 400 m at resolution 8).
 *
 * How: every cell within enough rings of the shape's middle to reach its
 * farthest corner is a candidate, and the candidates whose centre is inside
 * are kept.
 */
final class ZoneCells
{
    /** About 37,000 cells at resolution 8: a zone of roughly 60 km across. */
    public const MAX_RINGS = 110;

    public function __construct(private readonly H3Index $h3) {}

    public function resolution(): int
    {
        return (int) config('dispatch.h3.resolution');
    }

    /** @return list<string> sorted */
    public function cellsFor(ZoneGeometry $shape): array
    {
        $resolution = $this->resolution();
        $b = $shape->bounds();
        $midLat = ($b['min_lat'] + $b['max_lat']) / 2;
        $midLng = ($b['min_lng'] + $b['max_lng']) / 2;

        $farthest = max(
            self::km($midLat, $midLng, $b['min_lat'], $b['min_lng']),
            self::km($midLat, $midLng, $b['min_lat'], $b['max_lng']),
            self::km($midLat, $midLng, $b['max_lat'], $b['min_lng']),
            self::km($midLat, $midLng, $b['max_lat'], $b['max_lng']),
        );

        /*
         * Each ring moves out by at least 1.5 edge lengths. Real edges vary
         * around the published average, so count them a quarter shorter, and
         * add two rings to be sure the far corner is covered.
         */
        $edge = $this->h3->averageEdgeKm($resolution) * 0.75;
        $rings = (int) ceil($farthest / (1.5 * $edge)) + 2;

        if ($rings > self::MAX_RINGS) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'geometry' => [__('The zone is too large. Draw a smaller area, or split it into several zones.')],
            ]);
        }

        $centre = $this->h3->latLngToCell($midLat, $midLng, $resolution);
        $cells = [];

        foreach ($this->h3->gridDisk($centre, $rings) as $cell) {
            [$lat, $lng] = $this->h3->cellToLatLng($cell);
            if ($shape->contains($lat, $lng)) {
                $cells[] = $cell;
            }
        }

        if ($cells === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'geometry' => [__('The zone is too small: it does not reach the middle of any map cell. Draw a larger area.')],
            ]);
        }

        $cells = array_values(array_unique($cells));
        sort($cells);

        return $cells;
    }

    /** The cell a point falls in, at the zones' resolution. */
    public function cellAt(float $lat, float $lng): string
    {
        return $this->h3->latLngToCell($lat, $lng, $this->resolution());
    }

    private static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }
}
