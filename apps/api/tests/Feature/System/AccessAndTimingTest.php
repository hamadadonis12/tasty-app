<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Realtime\RealtimeAudiences;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\TransientToken;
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
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id]);

        $cashier = User::factory()->staff()->create();
        $membership = RestaurantUser::factory()->staff()->create(['restaurant_id' => $restaurant->id, 'user_id' => $cashier->id]);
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

    #[Test]
    public function signed_in_customers_on_one_network_each_get_their_own_limit(): void
    {
        // Audit NF-012: one carrier address, many customers.
        $first = User::factory()->create()->createToken('app')->plainTextToken;
        $second = User::factory()->create()->createToken('app')->plainTextToken;

        foreach (range(1, 60) as $_) {
            $this->withToken($first)->postJson('/api/v1/customer/cart/validate', [])->assertStatus(422);
            $this->app['auth']->forgetGuards();
        }

        $this->withToken($first)->postJson('/api/v1/customer/cart/validate', [])->assertStatus(429);
        $this->app['auth']->forgetGuards();

        // Same address, different customer: not blocked by the first one.
        $this->withToken($second)->postJson('/api/v1/customer/cart/validate', [])->assertStatus(422);
    }

    #[Test]
    public function the_admin_driver_list_does_not_grow_queries_with_each_driver(): void
    {
        // Audit G-159.
        $admin = User::factory()->admin()->create();
        $count = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->getJson('/api/v1/admin/drivers')->assertOk();

            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        Driver::factory()->count(2)->readyInGombe()->create();
        $count(); // Warms the permission cache, which the first request fills.
        $few = $count();

        Driver::factory()->count(8)->readyInGombe()->create();
        $many = $count();

        $this->assertSame($few, $many);
    }

    #[Test]
    public function signing_out_or_being_suspended_on_a_browser_session_does_not_crash(): void
    {
        // Audit G-170: a cookie session has no token that can be deleted.
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner->withAccessToken(new TransientToken), 'sanctum')
            ->postJson('/api/v1/auth/logout')->assertSuccessful();

        $this->app['auth']->forgetGuards();

        $suspended = User::factory()->owner()->create(['suspended_at' => now()]);
        $this->actingAs($suspended->withAccessToken(new TransientToken), 'sanctum')
            ->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
    }
}
