<?php

declare(strict_types=1);

namespace App\Application\Zones;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;

/**
 * A delivery zone's drawn shape: reading it from GeoJSON, checking it, and
 * answering "is this point inside" (enterprise gaps A4).
 *
 * Accepted: a GeoJSON Polygon, a Feature holding one, or a FeatureCollection
 * holding exactly one. A Polygon is an outer ring and, optionally, holes
 * (places inside the outline the zone does not serve, such as an airport).
 * Points are [longitude, latitude], as GeoJSON writes them.
 *
 * Refused, each with a sentence the console shows: anything that is not a
 * polygon, fewer than three distinct corners, coordinates off the globe, a
 * ring whose edges cross (a figure of eight has no clear inside), a hole
 * outside its outline or crossing another, and a shape with no area.
 *
 * The maths is done on longitude and latitude as if they were flat. Over a
 * city that is accurate to well under a metre, which is all a delivery zone
 * needs; zones crossing the 180th meridian are not supported.
 */
final class ZoneGeometry
{
    public const MAX_VERTICES = 500;

    public const MAX_HOLES = 20;

    /**
     * @param  list<list<array{0: float, 1: float}>>  $rings  outer ring first, then holes;
     *                                                        each closed (last point = first)
     */
    private function __construct(public readonly array $rings) {}

    /**
     * Read and check a shape. Throws a validation error naming the problem.
     *
     * @param  array<mixed>  $geojson
     */
    public static function fromGeoJson(array $geojson): self
    {
        $polygon = self::polygonOf($geojson);
        $coordinates = $polygon['coordinates'] ?? null;

        if (! is_array($coordinates) || $coordinates === [] || ! array_is_list($coordinates)) {
            self::refuse(__('The shape has no outline.'));
        }

        if (count($coordinates) > self::MAX_HOLES + 1) {
            self::refuse(__('A zone may have at most :count holes.', ['count' => self::MAX_HOLES]));
        }

        $rings = [];
        foreach ($coordinates as $index => $ring) {
            $rings[] = self::ring($ring, $index === 0);
        }

        $shape = new self($rings);
        $shape->checkRings();

        return $shape->normalisedOrientation();
    }

    /** As GeoJSON: a Polygon geometry, outer ring anticlockwise (RFC 7946). */
    public function toGeoJson(): array
    {
        return [
            'type' => 'Polygon',
            'coordinates' => array_map(
                fn (array $ring): array => array_map(fn (array $p): array => [round($p[0], 7), round($p[1], 7)], $ring),
                $this->rings,
            ),
        ];
    }

    /** Whether the point is inside the outline and in none of the holes. Edges count as inside. */
    public function contains(float $lat, float $lng): bool
    {
        foreach ($this->rings as $index => $ring) {
            $inRing = self::inRing($ring, $lng, $lat);

            if ($index === 0 && ! $inRing) {
                return false;
            }

            if ($index > 0 && $inRing && ! self::onBoundary($ring, $lng, $lat)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{min_lat: float, min_lng: float, max_lat: float, max_lng: float} */
    public function bounds(): array
    {
        $lngs = array_column($this->rings[0], 0);
        $lats = array_column($this->rings[0], 1);

        return ['min_lat' => min($lats), 'min_lng' => min($lngs), 'max_lat' => max($lats), 'max_lng' => max($lngs)];
    }

    public function vertexCount(): int
    {
        return array_sum(array_map(fn (array $r): int => count($r) - 1, $this->rings));
    }

    // --- Reading --------------------------------------------------------------

    /**
     * @param  array<mixed>  $geojson
     * @return array<mixed>
     */
    private static function polygonOf(array $geojson): array
    {
        $type = $geojson['type'] ?? null;

        if ($type === 'FeatureCollection') {
            $features = $geojson['features'] ?? null;
            if (! is_array($features) || count($features) !== 1) {
                self::refuse(__('Import one zone at a time: the file must hold exactly one shape.'));
            }
            $first = reset($features);

            return self::polygonOf(is_array($first) ? $first : []);
        }

        if ($type === 'Feature') {
            $geometry = $geojson['geometry'] ?? null;

            return self::polygonOf(is_array($geometry) ? $geometry : []);
        }

        if ($type === 'MultiPolygon') {
            self::refuse(__('The shape is made of several separate parts. Draw each part as its own zone.'));
        }

        if ($type !== 'Polygon') {
            self::refuse(__('The shape must be a polygon.'));
        }

        return $geojson;
    }

    /**
     * @return list<array{0: float, 1: float}>
     */
    private static function ring(mixed $ring, bool $outer): array
    {
        if (! is_array($ring) || ! array_is_list($ring)) {
            self::refuse(__('The shape must be a polygon.'));
        }

        $points = [];
        foreach ($ring as $position) {
            if (! is_array($position) || count($position) < 2 || ! is_numeric($position[0] ?? null) || ! is_numeric($position[1] ?? null)) {
                self::refuse(__('Every corner needs a longitude and a latitude.'));
            }

            $lng = (float) $position[0];
            $lat = (float) $position[1];

            if (! is_finite($lng) || ! is_finite($lat) || $lng < -180 || $lng > 180 || $lat < -90 || $lat > 90) {
                self::refuse(__('A corner is off the map: longitude must be between -180 and 180, latitude between -90 and 90.'));
            }

            $point = [$lng, $lat];

            // The same corner twice in a row (a double click) is one corner.
            if ($points !== [] && self::same(end($points), $point)) {
                continue;
            }

            $points[] = $point;
        }

        // Closed, as GeoJSON requires; an open ring from a drawing tool is closed here.
        if ($points !== [] && self::same($points[0], end($points))) {
            array_pop($points);
        }

        if (count($points) < 3) {
            self::refuse($outer ? __('A zone needs at least three corners.') : __('A hole needs at least three corners.'));
        }

        if (count($points) > self::MAX_VERTICES) {
            self::refuse(__('A zone may have at most :count corners.', ['count' => self::MAX_VERTICES]));
        }

        $points[] = $points[0];

        return $points;
    }

    // --- Checks ---------------------------------------------------------------

    private function checkRings(): void
    {
        foreach ($this->rings as $index => $ring) {
            if (self::crossesItself($ring)) {
                self::refuse($index === 0
                    ? __('The outline crosses itself. Move the corners so that no two edges cross.')
                    : __('A hole crosses itself.'));
            }

            if (abs(self::signedArea($ring)) < 1e-12) {
                self::refuse($index === 0 ? __('The shape has no area: its corners are on one line.') : __('A hole has no area.'));
            }
        }

        $outer = $this->rings[0];
        $holes = array_slice($this->rings, 1);

        foreach ($holes as $i => $hole) {
            if (self::ringsCross($outer, $hole) || ! self::inRing($outer, $hole[0][0], $hole[0][1])) {
                self::refuse(__('A hole must lie inside the outline.'));
            }

            foreach (array_slice($holes, $i + 1) as $other) {
                if (self::ringsCross($hole, $other) || self::inRing($hole, $other[0][0], $other[0][1]) || self::inRing($other, $hole[0][0], $hole[0][1])) {
                    self::refuse(__('Two holes overlap.'));
                }
            }
        }
    }

    /** Outer ring anticlockwise, holes clockwise. */
    private function normalisedOrientation(): self
    {
        $rings = [];
        foreach ($this->rings as $index => $ring) {
            $anticlockwise = self::signedArea($ring) > 0;
            $rings[] = ($index === 0) === $anticlockwise ? $ring : array_reverse($ring);
        }

        return new self($rings);
    }

    /** @param  list<array{0: float, 1: float}>  $ring */
    private static function crossesItself(array $ring): bool
    {
        $n = count($ring) - 1;

        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                // Neighbouring edges share a corner; that is not a crossing.
                if ($j === $i + 1 || ($i === 0 && $j === $n - 1)) {
                    // ...unless they fold back over each other.
                    if (self::foldsBack($ring, $i, $j, $n)) {
                        return true;
                    }

                    continue;
                }

                if (self::segmentsTouch($ring[$i], $ring[$i + 1], $ring[$j], $ring[$j + 1])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Two neighbouring edges lying on one line and pointing back over each
     * other (a spike) make a ring with no proper inside.
     *
     * @param  list<array{0: float, 1: float}>  $ring
     */
    private static function foldsBack(array $ring, int $i, int $j, int $n): bool
    {
        [$a, $b] = [$ring[$i], $ring[$i + 1]];
        [$c, $d] = [$ring[$j], $ring[$j + 1]];

        if (abs(self::cross($a, $b, $c)) > 1e-18 || abs(self::cross($a, $b, $d)) > 1e-18) {
            return false;
        }

        // Shared corner and the two far ends, all on one line: a spike when
        // the far ends are on the same side of the shared corner.
        $shared = $j === $i + 1 ? $b : $a;
        $farOne = $j === $i + 1 ? $a : $b;
        $farTwo = $j === $i + 1 ? $d : $c;

        $dot = ($farOne[0] - $shared[0]) * ($farTwo[0] - $shared[0]) + ($farOne[1] - $shared[1]) * ($farTwo[1] - $shared[1]);

        return $dot > 0 && $n > 2;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $a
     * @param  list<array{0: float, 1: float}>  $b
     */
    private static function ringsCross(array $a, array $b): bool
    {
        for ($i = 0; $i < count($a) - 1; $i++) {
            for ($j = 0; $j < count($b) - 1; $j++) {
                if (self::segmentsTouch($a[$i], $a[$i + 1], $b[$j], $b[$j + 1])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether segments p1-p2 and p3-p4 meet anywhere, ends included.
     *
     * @param  array{0: float, 1: float}  $p1
     * @param  array{0: float, 1: float}  $p2
     * @param  array{0: float, 1: float}  $p3
     * @param  array{0: float, 1: float}  $p4
     */
    private static function segmentsTouch(array $p1, array $p2, array $p3, array $p4): bool
    {
        $d1 = self::cross($p3, $p4, $p1);
        $d2 = self::cross($p3, $p4, $p2);
        $d3 = self::cross($p1, $p2, $p3);
        $d4 = self::cross($p1, $p2, $p4);

        if ((($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0))) {
            return true;
        }

        $eps = 1e-18;

        return (abs($d1) <= $eps && self::onSegment($p3, $p4, $p1))
            || (abs($d2) <= $eps && self::onSegment($p3, $p4, $p2))
            || (abs($d3) <= $eps && self::onSegment($p1, $p2, $p3))
            || (abs($d4) <= $eps && self::onSegment($p1, $p2, $p4));
    }

    /**
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $c
     */
    private static function cross(array $a, array $b, array $c): float
    {
        return ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
    }

    /**
     * $p is on segment a-b, given that the three are on one line.
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $p
     */
    private static function onSegment(array $a, array $b, array $p): bool
    {
        return $p[0] >= min($a[0], $b[0]) - 1e-12 && $p[0] <= max($a[0], $b[0]) + 1e-12
            && $p[1] >= min($a[1], $b[1]) - 1e-12 && $p[1] <= max($a[1], $b[1]) + 1e-12;
    }

    /** @param  list<array{0: float, 1: float}>  $ring */
    private static function signedArea(array $ring): float
    {
        $sum = 0.0;
        for ($i = 0; $i < count($ring) - 1; $i++) {
            $sum += $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
        }

        return $sum / 2;
    }

    /**
     * Even-odd test, with points on an edge counted as inside.
     *
     * @param  list<array{0: float, 1: float}>  $ring
     */
    private static function inRing(array $ring, float $x, float $y): bool
    {
        if (self::onBoundary($ring, $x, $y)) {
            return true;
        }

        $inside = false;
        for ($i = 0, $j = count($ring) - 2; $i < count($ring) - 1; $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];

            if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /** @param  list<array{0: float, 1: float}>  $ring */
    private static function onBoundary(array $ring, float $x, float $y): bool
    {
        for ($i = 0; $i < count($ring) - 1; $i++) {
            if (abs(self::cross($ring[$i], $ring[$i + 1], [$x, $y])) <= 1e-14 && self::onSegment($ring[$i], $ring[$i + 1], [$x, $y])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     */
    private static function same(array $a, array $b): bool
    {
        return abs($a[0] - $b[0]) < 1e-9 && abs($a[1] - $b[1]) < 1e-9;
    }

    private static function refuse(string $message): never
    {
        throw DomainException::of(ErrorCode::ValidationFailed, ['geometry' => [$message]]);
    }
}
