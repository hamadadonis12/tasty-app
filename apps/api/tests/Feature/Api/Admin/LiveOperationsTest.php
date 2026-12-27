<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Dispatch\DispatchService;
use App\Domain\Deliveries\DeliveryStage;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\FleetPartner;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The live operations map and giving an order to a chosen driver
 * (close-out: live operations map).
 */
final class LiveOperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));

        $this->admin = User::factory()->admin()->create();
        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function delivery(): Delivery
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        return app(DispatchService::class)->dispatch($order);
    }

    #[Test]
    public function beside_the_map_the_nearest_free_drivers_and_the_companies_short_of_drivers(): void
    {
        $this->branch->update(['lat' => -4.3167, 'lng' => 15.3000]);
        $waiting = $this->delivery();
        $near = Driver::factory()->readyInGombe()->create();
        $near->user->update(['name' => 'David Kabongo']);
        $company = FleetPartner::factory()->create(['name' => 'Kin Express', 'city_id' => $this->branch->city_id]);
        DB::table('fleet_shift_targets')->insert([
            'fleet_partner_id' => $company->id, 'weekday' => (int) now('Africa/Kinshasa')->dayOfWeekIso, 'hour' => (int) now('Africa/Kinshasa')->hour,
            'drivers_needed' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->actingAs($this->admin)->getJson('/api/v1/admin/live-operations/extras')->assertOk()->json('data');

        $this->assertSame([['driver_id' => $near->public_id, 'name' => 'David K.', 'km' => 0]], $data['nearest'][$waiting->public_id]);
        $kin = collect($data['companies'])->firstWhere('name', 'Kin Express');
        $this->assertSame(['name' => 'Kin Express', 'online' => 0, 'drivers' => 0, 'needed' => 3, 'short' => 3], $kin);
        $this->assertNull(end($data['companies'])['name'], 'TastyLife\'s own drivers come last');
        $this->assertNull($data['busy_fee']);
        // Nothing offered yet: TastyLife tries again by itself.
        $this->assertSame('retry', $data['auto'][$waiting->public_id]['state']);
        $this->assertIsArray($data['heat']);

        // Offered to a driver now: who, and until when.
        DB::table('dispatch_offers')->insert(['public_id' => (string) Str::uuid(), 'delivery_id' => $waiting->id, 'driver_id' => $near->id, 'rank' => 1, 'score' => 1,
            'status' => 'offered', 'offered_at' => now(), 'expires_at' => now()->addSeconds(40), 'created_at' => now(), 'updated_at' => now()]);
        $auto = $this->actingAs($this->admin)->getJson('/api/v1/admin/live-operations/extras')->json('data.auto.'.$waiting->public_id);
        $this->assertSame(['offered', 'David K.'], [$auto['state'], $auto['driver']]);
    }

    #[Test]
    public function the_map_shows_active_orders_and_online_drivers_with_counts(): void
    {
        Driver::factory()->readyInGombe()->create();
        $delivery = $this->delivery();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/live-operations')
            ->assertOk()
            ->assertJsonPath('data.counts.active', 1)
            ->assertJsonPath('data.counts.online_drivers', 1)
            ->assertJsonPath('data.orders.0.delivery_id', $delivery->public_id)
            ->assertJsonPath('data.orders.0.restaurant', 'Burger Lab')
            ->assertJsonPath('data.orders.0.stage_group', 'waiting')
            ->assertJsonPath('data.orders.0.late', false)
            ->assertJsonPath('data.driver_positions_hidden', false)
            ->assertJsonCount(1, 'data.drivers');

        // Looking at drivers' positions is on the audit trail.
        $this->assertTrue(AuditLog::where('action', 'drivers.live_location.view')->exists());
    }

    #[Test]
    public function an_order_waiting_too_long_for_a_driver_is_late_and_filters_find_it(): void
    {
        $delivery = $this->delivery();
        Carbon::setTestNow(now()->addMinutes(13));
        // Something happened recently, so it is late for want of a driver, not stuck.
        $delivery->forceFill(['updated_at' => now()->subMinute()])->saveQuietly();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/live-operations?late_only=1')
            ->assertOk()
            ->assertJsonPath('data.counts.late', 1)
            ->assertJsonPath('data.orders.0.late_reason', 'no_driver')
            ->assertJsonPath('data.orders.0.minutes_late', 3);

        $this->actingAs($this->admin)->getJson('/api/v1/admin/live-operations?stage=to_customer')
            ->assertOk()
            ->assertJsonCount(0, 'data.orders');
    }

    #[Test]
    public function an_order_past_its_arrival_window_is_late(): void
    {
        $delivery = $this->delivery();
        $delivery->forceFill(['dropoff_eta_at' => now()->subMinutes(30)])->save();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/live-operations')
            ->assertOk()
            ->assertJsonPath('data.orders.0.late_reason', 'past_arrival_window');
    }

    #[Test]
    public function without_the_live_location_permission_positions_are_hidden(): void
    {
        $limited = User::factory()->create();
        $limited->givePermissionTo('admin.delivery.view');
        Driver::factory()->readyInGombe()->create();

        $this->actingAs($limited)->getJson('/api/v1/admin/live-operations')
            ->assertOk()
            ->assertJsonPath('data.driver_positions_hidden', true)
            ->assertJsonPath('data.drivers', null)
            ->assertJsonPath('data.counts.online_drivers', 1);
    }

    #[Test]
    public function an_order_can_be_offered_to_a_chosen_driver_who_still_has_to_accept(): void
    {
        $delivery = $this->delivery();
        $chosen = Driver::factory()->readyInGombe()->create();

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/offer-to-driver", [
                'driver_id' => $chosen->public_id,
                'reason' => 'Closest driver on the map',
            ])
            ->assertOk()
            ->assertJsonPath('data.delivery_id', $delivery->public_id);

        $this->assertTrue(DispatchOffer::where('delivery_id', $delivery->id)->where('driver_id', $chosen->id)->where('status', 'offered')->exists());
        $this->assertSame(DeliveryStage::OfferPending, $delivery->fresh()?->stage);
        $this->assertTrue(AuditLog::where('action', 'delivery.offered_to_driver')->exists());
    }

    #[Test]
    public function an_offline_driver_is_refused_and_nothing_changes(): void
    {
        $delivery = $this->delivery();
        $offline = Driver::factory()->approved()->withVehicle()->create(['availability' => 'offline']);

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/offer-to-driver", [
                'driver_id' => $offline->public_id,
                'reason' => 'Trying them',
            ])
            ->assertUnprocessable();

        $this->assertFalse(DispatchOffer::where('driver_id', $offline->id)->exists());
    }

    #[Test]
    public function the_map_and_the_action_need_their_permissions(): void
    {
        $nobody = User::factory()->create();
        $delivery = $this->delivery();

        $this->actingAs($nobody)->getJson('/api/v1/admin/live-operations')->assertForbidden();
        $this->actingAs($nobody)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/offer-to-driver", [
                'driver_id' => (string) Str::uuid(), 'reason' => 'No access',
            ])->assertForbidden();
    }
}
