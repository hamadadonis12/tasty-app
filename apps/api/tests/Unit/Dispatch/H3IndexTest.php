<?php

declare(strict_types=1);

namespace Tests\Unit\Dispatch;

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;
use App\Domain\Providers\H3Index;
use App\Infrastructure\Dispatch\FfiH3Index;
use App\Infrastructure\Dispatch\UnavailableH3Index;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * H3 conversion and adjacency.
 *
 * These assert against the real Uber H3 library through FFI, not a stub. The
 * fixtures are genuine Kinshasa coordinates, because the resolution choice in
 * docs/architecture/h3-dispatch.md is justified by how these specific
 * distances fall out - if the library or the resolution changed underneath us,
 * the ring spans in that document would quietly stop being true.
 */
final class H3IndexTest extends TestCase
{
    private const GOMBE = [-4.3167, 15.3000];          // business district

    private const LIMETE = [-4.3667, 15.3667];         // industrial, ~8 km away

    private const NEAR_GOMBE = [-4.3220, 15.3040];     // ~600 m from Gombe

    private const RES = 8;

    private function h3(): H3Index
    {
        // The same library path the application uses. The H3 binding keeps
        // one loaded library per process and refuses a second path, so a
        // unit test loading it without the path broke every feature test
        // that ran after it in the same process.
        return new FfiH3Index(self::RES, getenv('H3_LIBRARY_PATH') ?: null);
    }

    #[Test]
    public function it_reports_itself_configured_when_the_library_loads(): void
    {
        $this->assertTrue($this->h3()->isConfigured());
    }

    #[Test]
    public function it_converts_coordinates_to_a_fifteen_character_cell(): void
    {
        $cell = $this->h3()->latLngToCell(...[...self::GOMBE, self::RES]);

        // The column is char(15). H3 indexes use the full 64-bit range, so
        // they are stored as hex strings rather than PHP integers, which are
        // signed and would corrupt the top of the range.
        $this->assertSame(15, strlen($cell));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{15}$/', $cell);
    }

    #[Test]
    public function it_is_stable_for_the_same_coordinates(): void
    {
        $h3 = $this->h3();

        $this->assertSame(
            $h3->latLngToCell(...[...self::GOMBE, self::RES]),
            $h3->latLngToCell(...[...self::GOMBE, self::RES]),
        );
    }

    #[Test]
    public function it_places_a_point_six_hundred_metres_away_in_an_adjacent_cell(): void
    {
        $h3 = $this->h3();

        $distance = $h3->gridDistance(
            $h3->latLngToCell(...[...self::GOMBE, self::RES]),
            $h3->latLngToCell(...[...self::NEAR_GOMBE, self::RES]),
        );

        // This is the whole case for resolution 8: a walkable-scale difference
        // shows up as one ring, so ranking separates candidates immediately.
        $this->assertSame(1, $distance);
    }

    #[Test]
    public function it_places_gombe_and_limete_far_outside_the_dispatch_radius(): void
    {
        $h3 = $this->h3();

        $distance = $h3->gridDistance(
            $h3->latLngToCell(...[...self::GOMBE, self::RES]),
            $h3->latLngToCell(...[...self::LIMETE, self::RES]),
        );

        // ~8 km apart. Well beyond the default max_ring of 4, which is correct:
        // through Kinshasa traffic that driver is not a usable answer, and the
        // seeded demo drivers must sit inside ring 4 to be offered work.
        $this->assertSame(11, $distance);
        $this->assertGreaterThan(4, $distance); // the default max_ring
    }

    #[Test]
    public function grid_disk_grows_by_the_hexagonal_series(): void
    {
        $h3 = $this->h3();
        $origin = $h3->latLngToCell(...[...self::GOMBE, self::RES]);

        // 1, 7, 19 - the centre plus 3k(k+1) surrounding cells.
        $this->assertCount(1, $h3->gridDisk($origin, 0));
        $this->assertCount(7, $h3->gridDisk($origin, 1));
        $this->assertCount(19, $h3->gridDisk($origin, 2));
    }

    #[Test]
    public function grid_ring_returns_only_the_cells_at_exactly_that_distance(): void
    {
        $h3 = $this->h3();
        $origin = $h3->latLngToCell(...[...self::GOMBE, self::RES]);

        $ring = $h3->gridRing($origin, 1);

        $this->assertCount(6, $ring);
        $this->assertNotContains($origin, $ring);

        foreach ($ring as $cell) {
            $this->assertSame(1, $h3->gridDistance($origin, $cell));
        }
    }

    #[Test]
    public function it_round_trips_a_cell_back_to_a_coordinate(): void
    {
        $h3 = $this->h3();
        $cell = $h3->latLngToCell(...[...self::GOMBE, self::RES]);

        [$lat, $lng] = $h3->cellToLatLng($cell);

        // The centre of the containing cell, not the original point: at
        // resolution 8 it lands within roughly half a kilometre.
        $this->assertEqualsWithDelta(self::GOMBE[0], $lat, 0.005);
        $this->assertEqualsWithDelta(self::GOMBE[1], $lng, 0.005);
        $this->assertSame($cell, $h3->latLngToCell($lat, $lng, self::RES));
    }

    #[Test]
    public function the_unavailable_adapter_refuses_rather_than_guessing(): void
    {
        $h3 = new UnavailableH3Index;

        $this->assertFalse($h3->isConfigured());

        // It must not silently fall back to circular-radius matching. A radius
        // search wearing the H3 name would be precisely the kind of quiet
        // misrepresentation the provider contract forbids.
        $this->expectException(H3NotConfiguredException::class);
        $h3->latLngToCell(...[...self::GOMBE, self::RES]);
    }
}
