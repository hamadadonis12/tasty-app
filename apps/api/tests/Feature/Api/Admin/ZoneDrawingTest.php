<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Customers\ServiceabilityService;
use App\Application\Zones\ZoneGeometry;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AuditLog;
use App\Models\City;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The zone drawing tool (enterprise gaps A4): a drawn polygon is checked,
 * turned into H3 cells, previewed, saved as a version and only then put in
 * use, with history, overlap warnings, audit and permission.
 */
final class ZoneDrawingTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    private City $city;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
        $this->city = City::query()->where('is_default', true)->firstOrFail();
    }

    /** A square of about 4.4 km around the test branch and address in Gombe. */
    private static function gombe(float $grow = 0.0): array
    {
        return ['type' => 'Polygon', 'coordinates' => [[
            [15.28 - $grow, -4.34 - $grow], [15.32 + $grow, -4.34 - $grow], [15.32 + $grow, -4.30 + $grow],
            [15.28 - $grow, -4.30 + $grow], [15.28 - $grow, -4.34 - $grow],
        ]]];
    }

    private function createZone(string $name = 'Gombe', ?array $geometry = null): array
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/admin/zones', [
            'name' => $name,
            'city_id' => $this->city->public_id,
            'geometry' => $geometry ?? self::gombe(),
            'note' => 'First outline',
        ])->assertCreated()->json('data');
    }

    #[Test]
    public function a_drawn_zone_is_saved_as_a_draft_and_serves_nobody_until_activated(): void
    {
        $zone = $this->createZone();

        $this->assertFalse($zone['active']);
        $this->assertSame(1, $zone['latest_version']['version']);
        $this->assertSame('draft', $zone['latest_version']['status']);
        $this->assertNull($zone['version_in_use']);
        $this->assertSame('Polygon', $zone['latest_version']['geometry']['type']);
        $this->assertSame(0, DeliveryZoneCell::query()->count());

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/zones/{$zone['id']}/versions/{$zone['latest_version']['id']}/activate")
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.version_in_use.version', 1);

        $model = DeliveryZone::query()->where('public_id', $zone['id'])->firstOrFail();
        $this->assertGreaterThan(15, $model->cells()->count());
        // The branch's own cell and the customer's home are inside.
        $this->assertTrue($model->covers((string) $this->branch->fresh()->h3_cell));

        // Put the branch in the zone: it delivers inside, and not far outside.
        $this->actingAs($this->admin)->putJson("/api/v1/admin/zones/{$zone['id']}/branches", ['branch_ids' => [$this->branch->public_id]])
            ->assertOk()->assertJsonPath('data.changed.added', 1);

        $service = app(ServiceabilityService::class);
        $this->assertTrue($service->branchCovers($this->branch->fresh(), ...self::HOME));
        $this->assertFalse($service->branchCovers($this->branch->fresh(), -4.45, 15.30));

        $this->assertSame(
            ['zone.created', 'zone.activated', 'zone.branches_changed'],
            AuditLog::query()->where('action', 'like', 'zone.%')->orderBy('id')->pluck('action')->all(),
        );
    }

    #[Test]
    public function an_edit_is_a_new_version_and_the_old_one_can_be_put_back(): void
    {
        $zone = $this->createZone();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/zones/{$zone['id']}/versions/{$zone['latest_version']['id']}/activate")->assertOk();
        $model = DeliveryZone::query()->where('public_id', $zone['id'])->firstOrFail();
        $before = $model->cells()->count();

        $edited = $this->actingAs($this->admin)->postJson("/api/v1/admin/zones/{$zone['id']}/versions", [
            'geometry' => self::gombe(0.02), 'note' => 'Wider',
        ])->assertCreated()->json('data');

        // Saving changes nothing customers see.
        $this->assertSame(2, $edited['latest_version']['version']);
        $this->assertSame(1, $edited['version_in_use']['version']);
        $this->assertSame($before, $model->cells()->count());

        $this->actingAs($this->admin)->postJson("/api/v1/admin/zones/{$zone['id']}/versions/{$edited['latest_version']['id']}/activate")->assertOk();
        $this->assertGreaterThan($before, $model->cells()->count());

        // Undo: version 1 again.
        $history = $this->actingAs($this->admin)->getJson("/api/v1/admin/zones/{$zone['id']}")->assertOk()->json('data.history');
        $this->assertSame(['active', 'retired'], array_column($history, 'status'));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/zones/{$zone['id']}/versions/{$history[1]['id']}/activate")->assertOk()
            ->assertJsonPath('data.version_in_use.version', 1);
        $this->assertSame($before, $model->cells()->count());
    }

    #[Test]
    public function a_shape_that_crosses_itself_or_is_not_a_polygon_is_refused_with_a_reason(): void
    {
        $bowtie = ['type' => 'Polygon', 'coordinates' => [[[15.28, -4.34], [15.32, -4.30], [15.32, -4.34], [15.28, -4.30], [15.28, -4.34]]]];

        $this->actingAs($this->admin)->postJson('/api/v1/admin/zones/preview', ['city_id' => $this->city->public_id, 'geometry' => $bowtie])
            ->assertUnprocessable()->assertJsonPath('error.details.geometry.0', 'The outline crosses itself. Move the corners so that no two edges cross.');

        foreach ([
            ['type' => 'Point', 'coordinates' => [15.3, -4.3]],
            ['type' => 'Polygon', 'coordinates' => [[[15.28, -4.34], [15.32, -4.34], [15.28, -4.34]]]],
            ['type' => 'Polygon', 'coordinates' => [[[15.28, -4.34], [215.0, -4.34], [15.3, -4.3], [15.28, -4.34]]]],
            ['type' => 'Polygon', 'coordinates' => [[[15.28, -4.34], [15.30, -4.34], [15.32, -4.34], [15.28, -4.34]]]],
            ['type' => 'MultiPolygon', 'coordinates' => []],
        ] as $bad) {
            $this->actingAs($this->admin)->postJson('/api/v1/admin/zones/preview', ['city_id' => $this->city->public_id, 'geometry' => $bad])
                ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['geometry']]]);
        }

        $this->assertSame(0, DeliveryZone::query()->count());
    }

    #[Test]
    public function the_shape_checks_handle_holes_open_rings_and_features(): void
    {
        // An open ring from a drawing tool, inside a GeoJSON Feature, with a hole.
        $shape = ZoneGeometry::fromGeoJson(['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Polygon', 'coordinates' => [
            [[0, 0], [0, 10], [10, 10], [10, 0]],
            [[4, 4], [6, 4], [6, 6], [4, 6]],
        ]]]);

        $this->assertTrue($shape->contains(1, 1));
        $this->assertFalse($shape->contains(5, 5));
        $this->assertTrue($shape->contains(0, 5));
        $this->assertFalse($shape->contains(11, 5));
        $this->assertSame(8, $shape->vertexCount());
        // Written back closed, outer ring anticlockwise.
        $ring = $shape->toGeoJson()['coordinates'][0];
        $this->assertSame($ring[0], end($ring));
        $this->assertSame([10.0, 0.0], $ring[1]);

        $this->expectException(DomainException::class);
        ZoneGeometry::fromGeoJson(['type' => 'Polygon', 'coordinates' => [
            [[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]],
            [[8, 8], [12, 8], [12, 12], [8, 12], [8, 8]],
        ]]);
    }

    #[Test]
    public function the_preview_warns_about_overlaps_and_shows_who_is_inside(): void
    {
        $first = $this->createZone('Gombe');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/zones/{$first['id']}/versions/{$first['latest_version']['id']}/activate")->assertOk();

        $preview = $this->actingAs($this->admin)->postJson('/api/v1/admin/zones/preview', [
            'city_id' => $this->city->public_id,
            'geometry' => self::gombe(0.01),
            'points' => [['lat' => self::HOME[0], 'lng' => self::HOME[1]], ['lat' => -4.6, 'lng' => 15.3]],
        ])->assertOk()->json('data');

        $this->assertSame('Gombe', $preview['overlaps'][0]['name']);
        $this->assertGreaterThan(0, $preview['overlaps'][0]['shared_cells']);
        $this->assertSame([true, false], array_column($preview['points'], 'inside'));
        $this->assertSame(1, $preview['addresses']['count']);
        // Map points are rounded: never an exact home.
        $this->assertSame(['lat' => -4.317, 'lng' => 15.3], $preview['addresses']['sample'][0]);
        $this->assertSame('Gombe', $preview['branches'][0]['name']);
        $this->assertArrayNotHasKey('cells', $preview);

        // Editing a zone: what the change adds and removes.
        $shrink = $this->actingAs($this->admin)->postJson('/api/v1/admin/zones/preview', [
            'zone_id' => $first['id'],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[15.30, -4.34], [15.32, -4.34], [15.32, -4.33], [15.30, -4.33], [15.30, -4.34]]]],
        ])->assertOk()->json('data');
        $this->assertGreaterThan(0, $shrink['change']['cells_removed']);
        $this->assertSame(1, $shrink['change']['addresses_lost']);
        $this->assertSame([], $shrink['overlaps']);
    }

    #[Test]
    public function the_zone_shows_the_fee_it_charges_and_exports_as_geojson(): void
    {
        $zone = $this->createZone();
        $model = DeliveryZone::query()->where('public_id', $zone['id'])->firstOrFail();
        DeliveryFeeRule::query()->create(['name' => 'Gombe fee', 'delivery_zone_id' => $model->id, 'base_fee_centimes' => 150000,
            'per_ring_centimes' => 0, 'minimum_order_centimes' => 500000, 'active' => true, 'public_id' => (string) Str::uuid()]);

        $this->actingAs($this->admin)->getJson("/api/v1/admin/zones/{$zone['id']}/impact")->assertOk()
            ->assertJsonPath('data.fee_rule.source', 'zone')
            ->assertJsonPath('data.fee_rule.minimum_order_centimes', 500000);

        $export = $this->actingAs($this->admin)->get('/api/v1/admin/zones/export')->assertOk();
        $this->assertSame('FeatureCollection', $export->json('type'));
        $this->assertSame('Gombe', $export->json('features.0.properties.name'));
        $this->assertSame('draft', $export->json('features.0.properties.version_status'));

        // What was exported can be imported again as a new zone.
        $this->createZone('Gombe copy', ['type' => 'FeatureCollection', 'features' => [$export->json('features.0')]]);
        $this->assertSame(2, DeliveryZone::query()->count());
    }

    #[Test]
    public function a_branch_cannot_use_a_zone_of_another_city_and_others_may_not_touch_zones(): void
    {
        $other = City::query()->create(['code' => 'lubumbashi', 'name' => 'Lubumbashi', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF', 'active' => true, 'is_default' => false]);
        $zone = $this->actingAs($this->admin)->postJson('/api/v1/admin/zones', [
            'name' => 'Centre', 'city_id' => $other->public_id, 'geometry' => self::gombe(),
        ])->assertCreated()->json('data');

        $this->actingAs($this->admin)->putJson("/api/v1/admin/zones/{$zone['id']}/branches", ['branch_ids' => [$this->branch->public_id]])
            ->assertUnprocessable();

        $this->actingAs($this->owner)->getJson('/api/v1/admin/zones')->assertForbidden();
        $this->actingAs($this->owner)->postJson('/api/v1/admin/zones/preview', ['city_id' => $other->public_id, 'geometry' => self::gombe()])
            ->assertForbidden();
    }
}
