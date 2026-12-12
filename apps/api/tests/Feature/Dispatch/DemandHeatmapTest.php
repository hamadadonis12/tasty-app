<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Cities\CityDemand;
use App\Application\Dispatch\DemandHeatmap;
use App\Models\Branch;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The demand map for drivers (enterprise gaps B2): busy neighbourhoods by
 * where orders are collected, never by customers, with a minimum count per
 * hexagon, cached for a few minutes.
 */
final class DemandHeatmapTest extends TestCase
{
    use RefreshDatabase;

    private Branch $gombe;

    private Branch $limete;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-10 18:30:00', 'UTC'));
        config(['dispatch.heatmap.min_orders' => 3, 'dispatch.heatmap.recent_minutes' => 60, 'dispatch.heatmap.history_weeks' => 4]);
        $this->gombe = Branch::factory()->create();
        $this->limete = Branch::factory()->inLimete()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function deliveriesAt(Branch $branch, int $count, Carbon $when): void
    {
        for ($i = 0; $i < $count; $i++) {
            $order = Order::factory()->create(['branch_id' => $branch->id]);
            Delivery::factory()->forOrder($order)->create(['created_at' => $when, 'updated_at' => $when]);
        }
    }

    private function city(): int
    {
        return (int) City::where('is_default', true)->value('id');
    }

    #[Test]
    public function busy_now_and_usually_busy_areas_show_and_a_quiet_one_does_not(): void
    {
        // Gombe: four orders in the last hour.
        $this->deliveriesAt($this->gombe, 4, now()->subMinutes(20));
        // Limete: two now (under the minimum), but one each week at this hour.
        $this->deliveriesAt($this->limete, 2, now()->subMinutes(10));
        foreach ([1, 2, 3, 4] as $week) {
            $this->deliveriesAt($this->limete, 1, now()->subWeeks($week)->addMinutes(5));
        }
        // Old and outside the window: not counted.
        $this->deliveriesAt($this->gombe, 5, now()->subDays(2));

        $map = app(DemandHeatmap::class)->forCity($this->city());

        $this->assertCount(2, $map['cells']);
        $byNow = collect($map['cells'])->keyBy(fn (array $c): string => $c['now'] ? 'now' : 'usual');
        $this->assertSame(3, $byNow['now']['level']);
        // Usually about one an hour against four now: the quietest level.
        $this->assertSame(1, $byNow['usual']['level']);
        $this->assertGreaterThan(0, $map['radius_m']);
        $this->assertSame(7, $map['resolution']);

        // Nothing about customers or counts is in the answer.
        foreach ($map['cells'] as $cell) {
            $this->assertSame(['cell', 'lat', 'lng', 'level', 'now'], array_keys($cell));
        }
    }

    #[Test]
    public function under_the_minimum_nothing_is_shown(): void
    {
        $this->deliveriesAt($this->gombe, 2, now()->subMinutes(5));

        $this->assertSame([], app(DemandHeatmap::class)->forCity($this->city())['cells']);
    }

    #[Test]
    public function the_map_is_worked_out_once_per_refresh_and_then_again(): void
    {
        $heatmap = app(DemandHeatmap::class);
        $this->assertSame([], $heatmap->forCity($this->city())['cells']);

        $this->deliveriesAt($this->gombe, 4, now()->subMinutes(5));
        // Still the cached answer.
        $this->assertSame([], $heatmap->forCity($this->city())['cells']);

        Carbon::setTestNow(now()->addSeconds((int) config('dispatch.heatmap.refresh_seconds') + 1));
        $this->assertCount(1, $heatmap->forCity($this->city())['cells']);
    }

    #[Test]
    public function the_driver_endpoint_serves_their_city_map_with_waiting_orders(): void
    {
        $this->deliveriesAt($this->gombe, 3, now()->subMinutes(5));
        app(CityDemand::class)->record($this->city(), 4, 2);
        $driver = Driver::factory()->approved()->create();

        $this->actingAs($driver->user)->getJson('/api/v1/driver/demand')
            ->assertOk()
            ->assertJsonPath('data.waiting_orders', 4)
            ->assertJsonPath('data.cells.0.level', 3)
            ->assertJsonPath('data.cells.0.now', true)
            ->assertJsonStructure(['data' => ['generated_at', 'refresh_seconds', 'radius_m', 'cells' => [['cell', 'lat', 'lng']]]]);
    }

    #[Test]
    public function a_customer_cannot_open_the_driver_map(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v1/driver/demand')->assertForbidden();
    }
}
