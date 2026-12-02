<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Realtime\RealtimeAudiences;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who hears what, and when caches and timers start (audit NF-014, NF-029,
 * NF-031).
 */
final class AccessAndTimingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function staff_kept_to_one_branch_do_not_hear_the_whole_restaurant(): void
    {
        $restaurant = Restaurant::factory()->create();
        $gombe = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        Branch::factory()->create(['restaurant_id' => $restaurant->id]);

        $owner = User::factory()->owner()->create();
        RestaurantUser::create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id, 'role' => 'owner']);

        $cashier = User::factory()->staff()->create();
        $membership = RestaurantUser::create(['restaurant_id' => $restaurant->id, 'user_id' => $cashier->id, 'role' => 'staff']);
        $membership->branches()->attach($gombe->id);

        $audiences = app(RealtimeAudiences::class);

        $this->assertTrue($audiences->includes($owner, 'restaurant', (int) $restaurant->id));
        $this->assertFalse($audiences->includes($cashier, 'restaurant', (int) $restaurant->id));
        $this->assertTrue($audiences->includes($cashier, 'branch', (int) $gombe->id));
    }

    #[Test]
    public function the_menu_cache_is_cleared_only_once_the_save_is_final(): void
    {
        $restaurant = Restaurant::factory()->create();
        $version = fn (): int => (int) Cache::get('catalogue:version', 1);
        $before = $version();

        DB::transaction(function () use ($restaurant, $version, $before): void {
            $restaurant->update(['name' => 'Renamed']);
            // Still inside the save: a reader now must not cache under a new version.
            $this->assertSame($before, $version());
        });

        $this->assertGreaterThan($before, $version());
    }

    #[Test]
    public function the_waiting_time_counts_from_when_the_food_was_ready(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));
        $branch = Branch::factory()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);

        // A later, unrelated change to the order must not restart the clock.
        Carbon::setTestNow(now()->addMinutes(9));
        $order->touch();
        Carbon::setTestNow(now()->addMinute());

        $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/v1/admin/orders/awaiting-dispatch')
            ->assertOk()
            ->assertJsonPath('data.0.ready_for_seconds', 600);

        Carbon::setTestNow();
    }
}
