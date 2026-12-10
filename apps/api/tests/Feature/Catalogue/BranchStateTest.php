<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\CatalogueCache;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use App\Models\MenuAvailabilityWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * One state per branch for the customer app's labels (customer app audit,
 * P0 items 1 and 3): open, busy, paused, closed, closed today - the same on
 * the restaurant list and on the menu.
 */
final class BranchStateTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Thursday 10:00 in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->buildShop();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function listing(): TestResponse
    {
        app(CatalogueCache::class)->bump();

        return $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1])->assertOk();
    }

    private function menu(): TestResponse
    {
        return $this->getJson("/api/v1/customer/branches/{$this->branch->public_id}/menu?lat=".self::HOME[0].'&lng='.self::HOME[1])->assertOk();
    }

    /** Opening hours replaced by one window every day. */
    private function hours(string $opens, string $closes): void
    {
        BranchHour::where('branch_id', $this->branch->id)->delete();

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, $opens, $closes)->create(['branch_id' => $this->branch->id]);
        }
    }

    private function assertState(string $code, ?string $opensAt = null, ?int $extraMinutes = null): void
    {
        foreach (['data.restaurants.0.state' => $this->listing(), 'data.branch.state' => $this->menu()] as $path => $response) {
            $response->assertJsonPath("{$path}.code", $code)
                ->assertJsonPath("{$path}.opens_at", $opensAt)
                ->assertJsonPath("{$path}.extra_minutes", $extraMinutes);
        }
    }

    #[Test]
    public function an_open_branch_is_open(): void
    {
        $this->assertState('open');
    }

    #[Test]
    public function a_busy_branch_is_busy_and_still_orderable_never_closed(): void
    {
        $this->branch->forceFill(['busy_extra_minutes' => 20, 'busy_until' => now()->addHour()])->save();

        $this->assertState('busy', extraMinutes: 20);
        $this->listing()->assertJsonPath('data.restaurants.0.orderable', true);
    }

    #[Test]
    public function a_pause_says_when_it_ends(): void
    {
        BranchClosure::factory()->create([
            'branch_id' => $this->branch->id,
            'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addMinutes(45),
        ]);

        $this->assertState('paused', '2026-12-03T09:45:00+00:00');
    }

    #[Test]
    public function a_pause_with_no_end_has_no_time(): void
    {
        BranchClosure::factory()->indefinite()->create([
            'branch_id' => $this->branch->id,
            'starts_at' => now()->subMinutes(5),
        ]);

        $this->assertState('paused');
    }

    #[Test]
    public function a_pause_is_seen_on_the_menu_without_waiting_for_the_cache(): void
    {
        // A pause set to start in two minutes; the menu is cached meanwhile.
        BranchClosure::factory()->create([
            'branch_id' => $this->branch->id,
            'starts_at' => now()->addMinutes(2),
            'ends_at' => now()->addMinutes(30),
        ]);
        $this->menu()->assertJsonPath('data.branch.state.code', 'open');

        // It starts with no write to clear the cache.
        Carbon::setTestNow(now()->addMinutes(3));

        $this->menu()->assertJsonPath('data.branch.state.code', 'paused');
    }

    #[Test]
    public function before_opening_it_is_closed_and_opens_later_today(): void
    {
        $this->hours('12:00:00', '22:00:00');

        // 12:00 in Kinshasa is 11:00 UTC.
        $this->assertState('closed', '2026-12-03T11:00:00+00:00');
    }

    #[Test]
    public function after_the_last_service_it_is_closed_for_today(): void
    {
        $this->hours('06:00:00', '09:30:00');

        $this->assertState('closed_today', '2026-12-04T05:00:00+00:00');
    }

    #[Test]
    public function a_dish_outside_its_serving_hours_says_when_it_is_next_served(): void
    {
        foreach ([3, 4] as $weekday) {
            MenuAvailabilityWindow::create([
                'menu_category_id' => $this->category->id,
                'weekday' => $weekday,
                'starts_at' => '06:00',
                'ends_at' => '09:30',
            ]);
        }
        app(CatalogueCache::class)->bump();

        // 10:00 Thursday: breakfast is over until 06:00 Friday (05:00 UTC).
        $this->menu()
            ->assertJsonPath('data.categories.0.items.0.available', false)
            ->assertJsonPath('data.categories.0.items.0.availability', 'available')
            ->assertJsonPath('data.categories.0.items.0.available_from', '2026-12-04T05:00:00+00:00');
    }

    #[Test]
    public function a_dish_served_now_has_no_time(): void
    {
        $this->menu()->assertJsonPath('data.categories.0.items.0.available_from', null);
    }
}
