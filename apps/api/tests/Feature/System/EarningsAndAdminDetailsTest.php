<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Audit\AuditLogger;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Earnings\EarningsLedger;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Earnings details (audit G-175) and admin/owner details (audit G-176).
 */
final class EarningsAndAdminDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // --- G-175 ------------------------------------------------------------------

    #[Test]
    public function the_payout_rate_is_set_in_one_place_and_the_earnings_breakdown_agrees(): void
    {
        config(['dispatch.payout.base_centimes' => 200000, 'dispatch.payout.per_ring_centimes' => 10000]);

        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        $expected = 200000 + ((int) $delivery->dropoff_grid_distance * 10000);
        $this->assertSame($expected, $delivery->payout_centimes);

        $delivery->forceFill(['driver_id' => $driver->id])->save();
        $earning = app(EarningsLedger::class)->recordFor($delivery);

        $this->assertSame(200000, $earning?->breakdown['base_centimes']);
        $this->assertSame($expected - 200000, $earning?->breakdown['distance_centimes']);
    }

    #[Test]
    public function declining_keeps_the_drivers_place_in_the_queue(): void
    {
        $driver = Driver::factory()->readyInGombe()->idleFor(60)->create();
        $waitingSince = $driver->idle_since?->toIso8601String();

        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        app(OfferAcceptance::class)->decline($delivery->offers()->where('driver_id', $driver->id)->sole(), $driver);

        $this->assertSame($waitingSince, $driver->fresh()?->idle_since?->toIso8601String());
    }

    #[Test]
    public function a_missed_offer_keeps_the_drivers_place_in_the_queue(): void
    {
        $driver = Driver::factory()->readyInGombe()->idleFor(60)->create();
        $waitingSince = $driver->idle_since?->toIso8601String();

        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        app(DispatchService::class)->dispatch($order);

        Carbon::setTestNow(now()->addMinutes(5));
        $this->artisan('dispatch:sweep')->assertSuccessful();

        $this->assertSame('expired', DispatchOffer::query()->where('driver_id', $driver->id)->value('status'));
        $this->assertSame($waitingSince, $driver->fresh()?->idle_since?->toIso8601String());
    }

    #[Test]
    public function re_dispatch_asks_as_many_drivers_as_the_broadcast_setting_says(): void
    {
        config(['dispatch.broadcast_count' => 2]);

        $first = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $this->assertSame(1, $delivery->offers()->count());

        Driver::factory()->readyInGombe()->create();
        Driver::factory()->readyInGombe()->create();

        app(OfferAcceptance::class)->decline($delivery->offers()->where('driver_id', $first->id)->sole(), $first);

        $this->assertSame(2, DispatchOffer::query()->where('delivery_id', $delivery->id)->where('status', 'offered')->count());
    }

    // --- G-176 ------------------------------------------------------------------

    #[Test]
    public function two_branches_with_the_same_name_are_reported_apart(): void
    {
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id]);

        foreach ([Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']),
            Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe'])] as $branch) {
            Order::factory()->status(OrderStatus::Delivered)->create(['branch_id' => $branch->id, 'delivered_at' => now()]);
        }

        $rows = $this->actingAs($owner)->getJson('/api/v1/owner/branches/all/reports')->assertOk()->json('data.by_branch');

        $this->assertCount(2, $rows);
        $this->assertNotSame($rows[0]['branch_id'], $rows[1]['branch_id']);
        $this->assertSame(1, $rows[0]['orders']);
    }

    #[Test]
    public function removing_a_staff_member_ends_their_access(): void
    {
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id]);
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $restaurant->id, 'user_id' => $staff->id]);
        $staff->createToken('owner-portal:test');

        $this->actingAs($owner)->deleteJson("/api/v1/owner/restaurants/{$restaurant->public_id}/staff/{$staff->public_id}")
            ->assertNoContent();

        $staff->refresh();
        $this->assertFalse($staff->hasRole('restaurant_staff'));
        $this->assertSame(0, $staff->tokens()->count());
    }

    #[Test]
    public function stuck_means_the_same_on_the_dashboard_and_in_the_deliveries_list(): void
    {
        $admin = User::factory()->admin()->create();
        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        Delivery::query()->whereKey($delivery->id)->update(['updated_at' => now()->subMinutes(Delivery::STUCK_AFTER_MINUTES + 1)]);

        $dashboard = $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.deliveries.stuck');
        $list = $this->actingAs($admin)->getJson('/api/v1/admin/deliveries?stuck=1')->assertOk()->json('data');

        $this->assertSame(1, $dashboard);
        $this->assertCount($dashboard, $list);
    }

    #[Test]
    public function the_audit_to_date_includes_the_whole_last_day(): void
    {
        $admin = User::factory()->admin()->create();
        // 23:30 in Kinshasa on 3 December.
        Carbon::setTestNow(Carbon::parse('2026-12-03 22:30:00', 'UTC'));
        app(AuditLogger::class)->record('test.late_entry', actor: $admin);

        $this->actingAs($admin)->getJson('/api/v1/admin/audit-logs?from=2026-12-03&to=2026-12-03&action=test.')
            ->assertOk()->assertJsonCount(1, 'data');
    }
}
