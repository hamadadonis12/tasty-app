<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Application\Dispatch\DriverEligibility;
use App\Application\Drivers\Fleets;
use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Role;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverCashEntry;
use App\Models\DriverShift;
use App\Models\FleetMember;
use App\Models\FleetPartner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Fleet partners (docs/fleet/README.md): courier companies whose own drivers
 * deliver TastyLife orders, managed in the console and run in the fleet portal.
 */
final class FleetPartnersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();
        // Wednesday 16 December, 11:00 in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'UTC'));
        $this->admin = User::factory()->adminWith(AdminRole::SuperAdmin)->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function city(): City
    {
        return City::query()->where('is_default', true)->firstOrFail();
    }

    /** @return array{0: FleetPartner, 1: User} the fleet and its owner's login */
    private function fleet(string $name = 'Kin Express Logistics', string $role = FleetMember::OWNER): array
    {
        $fleet = app(Fleets::class)->create(['name' => $name, 'city_id' => $this->city()->public_id], $this->admin);
        $login = User::factory()->withRole(Role::FleetManager)->create();
        FleetMember::create(['fleet_partner_id' => $fleet->id, 'user_id' => $login->id, 'role' => $role]);

        return [$fleet, $login];
    }

    private function fleetDriver(FleetPartner $fleet): Driver
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $driver->forceFill(['managed_by' => 'fleet', 'fleet_partner_id' => $fleet->id])->save();

        return $driver->fresh();
    }

    // --- The console ------------------------------------------------------------

    #[Test]
    public function an_administrator_creates_a_fleet_with_its_owner(): void
    {
        $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/fleets', [
            'name' => 'Kin Express Logistics',
            'city_id' => $this->city()->public_id,
            'contact_phone' => '+243810000000',
            'owner_name' => 'Didier Kabongo',
            'owner_email' => 'Didier@KinExpress.test',
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Kin Express Logistics')
            ->assertJsonPath('data.members', 1)
            ->assertJsonPath('data.members_list.0.role', 'owner');

        $owner = User::query()->where('email', 'didier@kinexpress.test')->firstOrFail();
        $this->assertTrue($owner->hasRole(Role::FleetManager->value));
        $this->assertDatabaseHas('audit_logs', ['action' => 'fleet.created']);

        // The same name twice in a city is refused.
        $this->actingAs($this->admin)->postJson('/api/v1/admin/fleets', [
            'name' => 'kin express logistics', 'city_id' => $this->city()->public_id,
            'owner_name' => 'X', 'owner_email' => 'x@kinexpress.test',
        ])->assertStatus(422);

        // The new company is the only outside one (the city's TastyLife Logistics may be listed too).
        $list = $this->actingAs($this->admin)->getJson('/api/v1/admin/fleets')->assertOk();
        $this->assertCount(1, collect($list->json('data'))->where('is_tastylife', false));
        $this->actingAs($this->admin)->getJson('/api/v1/admin/fleets/'.$response->json('data.id'))->assertOk();
    }

    #[Test]
    public function managing_fleets_needs_the_fleet_permission(): void
    {
        $support = User::factory()->adminWith(AdminRole::SupportAgent)->create();

        $this->actingAs($support)->getJson('/api/v1/admin/fleets')->assertForbidden();
    }

    #[Test]
    public function an_administrator_moves_an_approved_driver_to_a_fleet_and_back(): void
    {
        [$fleet] = $this->fleet();
        $driver = Driver::factory()->readyInGombe()->create();

        $this->actingAs($this->admin)->postJson("/api/v1/admin/fleets/{$fleet->public_id}/drivers", [
            'driver_id' => $driver->public_id, 'reason' => 'Signed with Kin Express',
        ])->assertOk()->assertJsonPath('data.managed_by', 'fleet');

        $this->assertSame($fleet->id, (int) $driver->fresh()->fleet_partner_id);
        $this->assertTrue($driver->fresh()->worksForDispatch());

        $this->actingAs($this->admin)->postJson('/api/v1/admin/fleets/tastylife/drivers', [
            'driver_id' => $driver->public_id, 'reason' => 'Back to TastyLife',
        ])->assertOk()->assertJsonPath('data.managed_by', 'tastylife');
        $this->assertNull($driver->fresh()->fleet_partner_id);
    }

    #[Test]
    public function a_driver_carrying_an_order_is_not_moved(): void
    {
        [$fleet] = $this->fleet();
        $driver = Driver::factory()->readyInGombe()->create();
        Delivery::factory()->carriedBy($driver)->create();

        $this->actingAs($this->admin)->postJson("/api/v1/admin/fleets/{$fleet->public_id}/drivers", [
            'driver_id' => $driver->public_id, 'reason' => 'Signed with Kin Express',
        ])->assertStatus(409);
    }

    // --- Dispatch ---------------------------------------------------------------

    #[Test]
    public function a_suspended_fleet_or_a_paused_driver_gets_no_orders(): void
    {
        [$fleet] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        $this->assertTrue($driver->worksForDispatch());

        app(Fleets::class)->pause($driver, 'Late twice today', $this->admin);
        $this->assertFalse($driver->fresh()->worksForDispatch());
        app(Fleets::class)->resume($driver->fresh(), $this->admin);
        $this->assertTrue($driver->fresh()->worksForDispatch());

        app(Fleets::class)->suspend($fleet, 'Contract ended', $this->admin);
        $this->assertFalse($driver->fresh()->load('fleetPartner')->worksForDispatch());

        // A driver who left a fleet waits for TastyLife.
        $other = $this->fleetDriver($this->fleet('Other fleet')[0]);
        app(Fleets::class)->release($other, 'Left', $this->admin);
        $this->assertSame(Fleets::UNASSIGNED, $other->fresh()->managed_by);
        $this->assertFalse($other->fresh()->worksForDispatch());
    }

    #[Test]
    public function a_fleet_that_requires_shifts_sends_orders_only_during_one(): void
    {
        [$fleet, $owner] = $this->fleet();
        $fleet->forceFill(['require_shift' => true])->save();
        $driver = $this->fleetDriver($fleet);
        $delivery = Delivery::factory()->create();

        $this->assertSame(DriverEligibility::NO_SHIFT, app(DriverEligibility::class)->rejectFor($driver->fresh(), $delivery));

        $this->actingAs($owner)->postJson('/api/v1/fleet/shifts', [
            'driver_id' => $driver->public_id,
            'starts_at' => now()->subHour()->toIso8601String(),
            'ends_at' => now()->addHours(3)->toIso8601String(),
        ])->assertCreated();

        $this->assertNotSame(DriverEligibility::NO_SHIFT, app(DriverEligibility::class)->rejectFor($driver->fresh(), $delivery));
    }

    // --- The fleet portal -------------------------------------------------------

    #[Test]
    public function the_portal_shows_only_the_fleets_own_drivers_and_deliveries(): void
    {
        [$fleet, $owner] = $this->fleet();
        [$other] = $this->fleet('Other fleet');
        $mine = $this->fleetDriver($fleet);
        $theirs = $this->fleetDriver($other);
        $myDelivery = Delivery::factory()->carriedBy($mine, DeliveryStage::AtRestaurant)->create();
        $theirDelivery = Delivery::factory()->carriedBy($theirs)->create();

        $this->actingAs($owner)->getJson('/api/v1/fleet/me')->assertOk()
            ->assertJsonPath('data.fleet.name', 'Kin Express Logistics')
            ->assertJsonPath('data.role', 'owner');

        $live = $this->actingAs($owner)->getJson('/api/v1/fleet/live')->assertOk();
        $live->assertJsonPath('data.counts.drivers', 1)
            ->assertJsonPath('data.counts.delivering', 1)
            ->assertJsonPath('data.drivers.0.driver_id', $mine->public_id)
            ->assertJsonPath('data.drivers.0.step', 2)
            ->assertJsonPath('data.deliveries.0.delivery_id', $myDelivery->public_id);
        $this->assertStringNotContainsString($theirs->public_id, $live->getContent());

        $this->actingAs($owner)->getJson("/api/v1/fleet/deliveries/{$myDelivery->public_id}")->assertOk()
            ->assertJsonPath('data.can_release', true);
        $this->actingAs($owner)->getJson("/api/v1/fleet/deliveries/{$theirDelivery->public_id}")->assertNotFound();
        $this->actingAs($owner)->getJson("/api/v1/fleet/drivers/{$theirs->public_id}")->assertNotFound();

        $this->actingAs($owner)->getJson('/api/v1/fleet/drivers')->assertOk()
            ->assertJsonPath('data.summary.drivers', 1)
            ->assertJsonPath('data.drivers.0.status', 'delivering');
        $this->actingAs($owner)->getJson("/api/v1/fleet/drivers/{$mine->public_id}")->assertOk()
            ->assertJsonCount(7, 'data.last_7_days');
    }

    #[Test]
    public function only_fleet_logins_of_an_active_fleet_get_in(): void
    {
        [$fleet, $owner] = $this->fleet();
        $restaurantOwner = User::factory()->owner()->create();

        $this->actingAs($restaurantOwner)->getJson('/api/v1/fleet/me')->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/v1/fleet/me')->assertForbidden();

        app(Fleets::class)->suspend($fleet, 'Contract ended', $this->admin);
        $this->actingAs($owner)->getJson('/api/v1/fleet/me')->assertForbidden()
            ->assertJsonPath('error.details.reason', 'Contract ended');
    }

    #[Test]
    public function a_dispatcher_does_not_see_the_money_or_the_team(): void
    {
        [$fleet, $owner] = $this->fleet();
        $dispatcher = User::factory()->withRole(Role::FleetManager)->create();
        FleetMember::create(['fleet_partner_id' => $fleet->id, 'user_id' => $dispatcher->id, 'role' => FleetMember::DISPATCHER]);

        $this->actingAs($dispatcher)->getJson('/api/v1/fleet/live')->assertOk();
        $this->actingAs($dispatcher)->getJson('/api/v1/fleet/money')->assertForbidden();
        $this->actingAs($dispatcher)->getJson('/api/v1/fleet/members')->assertForbidden();

        $this->actingAs($owner)->getJson('/api/v1/fleet/money')->assertOk()->assertJsonPath('data.currency', 'CDF');
        $this->actingAs($owner)->getJson('/api/v1/fleet/members')->assertOk()->assertJsonCount(2, 'data');
    }

    #[Test]
    public function the_last_owner_stays(): void
    {
        [$fleet, $owner] = $this->fleet();
        $member = FleetMember::query()->where('user_id', $owner->id)->firstOrFail();

        $this->actingAs($this->admin)->deleteJson("/api/v1/admin/fleets/{$fleet->public_id}/members/{$member->id}")->assertStatus(422);
    }

    #[Test]
    public function a_fleet_brings_in_a_new_sign_up_but_never_takes_an_approved_driver(): void
    {
        [, $owner] = $this->fleet();
        $new = Driver::factory()->create();
        $approved = Driver::factory()->approved()->create();

        $this->actingAs($owner)->postJson('/api/v1/fleet/drivers', ['phone' => (string) $new->user->phone])->assertCreated();
        $this->assertSame('fleet', $new->fresh()->managed_by);
        $this->assertSame(KycStatus::Pending, $new->fresh()->kyc_status);

        $this->actingAs($owner)->postJson('/api/v1/fleet/drivers', ['phone' => (string) $approved->user->phone])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/v1/fleet/drivers', ['phone' => '+243899999999'])->assertStatus(422);
        $this->assertSame('tastylife', $approved->fresh()->managed_by);
    }

    #[Test]
    public function a_fleet_pauses_resumes_and_lets_go_of_its_drivers(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);

        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/pause", ['reason' => 'No helmet'])->assertOk();
        $this->assertNotNull($driver->fresh()->fleet_paused_at);
        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/resume")->assertOk();
        $this->assertNull($driver->fresh()->fleet_paused_at);
        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/release", ['reason' => 'Left the company'])->assertNoContent();
        $this->assertSame('offline', $driver->fresh()->availability);
        $this->assertNull($driver->fresh()->fleet_partner_id);
    }

    #[Test]
    public function a_driver_who_leaves_a_fleet_keeps_none_of_its_shifts(): void
    {
        [$fleet, $owner] = $this->fleet();
        [$other] = $this->fleet('Rapide RDC');
        $driver = $this->fleetDriver($fleet);
        $tomorrow = DriverShift::factory()->create(['driver_id' => $driver->id, 'fleet_partner_id' => $fleet->id]);
        $underWay = DriverShift::factory()->create([
            'driver_id' => $driver->id, 'fleet_partner_id' => $fleet->id,
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(2),
        ]);
        $finished = DriverShift::factory()->create([
            'driver_id' => $driver->id, 'fleet_partner_id' => $fleet->id,
            'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHours(4),
        ]);

        // Moved by TastyLife to another fleet: the old fleet's future shifts go.
        app(Fleets::class)->assignDriver($driver, $other, 'Moved', $this->admin);
        $this->assertSame('cancelled', $tomorrow->fresh()->status);
        $this->assertSame('cancelled', $underWay->fresh()->status);
        $this->assertSame('booked', $finished->fresh()->status, 'past shifts stay as they were');

        // Let go by the new fleet: its shift goes too, nobody else's.
        $withOther = DriverShift::factory()->create(['driver_id' => $driver->id, 'fleet_partner_id' => $other->id]);
        $elsewhere = DriverShift::factory()->create(['fleet_partner_id' => $other->id]);
        app(Fleets::class)->release($driver->fresh(), 'Left', $this->admin);
        $this->assertSame('cancelled', $withOther->fresh()->status);
        $this->assertSame('booked', $elsewhere->fresh()->status);
    }

    #[Test]
    public function a_fleet_hands_an_order_back_to_dispatch_before_pickup_only(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        $delivery = Delivery::factory()->carriedBy($driver, DeliveryStage::ToRestaurant)->create();

        $this->actingAs($owner)->postJson("/api/v1/fleet/deliveries/{$delivery->public_id}/release", ['reason' => 'Flat tyre'])->assertOk();
        $this->assertSame(DeliveryStage::Reassigned, $delivery->fresh()->stage);

        $collected = Delivery::factory()->carriedBy($driver, DeliveryStage::ToCustomer)->create();
        $this->actingAs($owner)->postJson("/api/v1/fleet/deliveries/{$collected->public_id}/release", ['reason' => 'Flat tyre'])->assertStatus(409);
    }

    #[Test]
    public function a_message_reaches_the_fleets_drivers_only(): void
    {
        [$fleet, $owner] = $this->fleet();
        $mine = $this->fleetDriver($fleet);
        $outsider = Driver::factory()->approved()->create();

        $this->actingAs($owner)->postJson('/api/v1/fleet/messages', ['text' => 'Rain in Gombe: take care'])
            ->assertOk()->assertJsonPath('data.sent_to', 1);

        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $mine->user_id)->count());
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $outsider->user_id)->count());
    }

    // --- Shifts -----------------------------------------------------------------

    #[Test]
    public function shifts_never_overlap_and_the_board_counts_them_against_the_targets(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        // Today 18:00 to 22:00 in Kinshasa.
        $start = Carbon::parse('2026-12-16 18:00', 'Africa/Kinshasa');

        $this->actingAs($owner)->postJson('/api/v1/fleet/shifts', [
            'driver_id' => $driver->public_id, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHours(4)->toIso8601String(),
        ])->assertCreated();
        $this->actingAs($owner)->postJson('/api/v1/fleet/shifts', [
            'driver_id' => $driver->public_id, 'starts_at' => $start->copy()->addHours(2)->toIso8601String(), 'ends_at' => $start->copy()->addHours(5)->toIso8601String(),
        ])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/v1/fleet/shifts', [
            'driver_id' => $driver->public_id, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHours(13)->toIso8601String(),
        ])->assertStatus(422);

        $targets = array_fill(0, 24, 0);
        $targets[19] = 3;
        $this->actingAs($owner)->putJson('/api/v1/fleet/shift-targets', ['targets' => ['3' => $targets]])->assertOk();

        $board = $this->actingAs($owner)->getJson('/api/v1/fleet/shifts?date=2026-12-16')->assertOk();
        $board->assertJsonPath('data.hours.19.needed', 3)
            ->assertJsonPath('data.hours.19.booked', 1)
            ->assertJsonPath('data.hours.19.short', 2)
            ->assertJsonPath('data.rows.0.shifts.0.from', 18)
            ->assertJsonPath('data.rows.0.shifts.0.to', 22)
            ->assertJsonPath('data.now_hour', 11);

        $shift = $board->json('data.rows.0.shifts.0.id');
        $this->actingAs($owner)->deleteJson("/api/v1/fleet/shifts/{$shift}")->assertNoContent();
        $this->actingAs($owner)->getJson('/api/v1/fleet/shifts?date=2026-12-16')->assertJsonPath('data.hours.19.booked', 0);
    }

    #[Test]
    public function a_driver_sees_the_shifts_their_fleet_booked_and_no_one_elses(): void
    {
        [$fleet, $owner] = $this->fleet();
        $fleet->forceFill(['require_shift' => true])->save();
        $driver = $this->fleetDriver($fleet);
        $other = $this->fleetDriver($fleet);
        $start = Carbon::parse('2026-12-16 18:00', 'Africa/Kinshasa');

        foreach ([$driver, $other] as $who) {
            $this->actingAs($owner)->postJson('/api/v1/fleet/shifts', [
                'driver_id' => $who->public_id, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHours(4)->toIso8601String(),
            ])->assertCreated();
        }
        // Tomorrow morning, and one more than a week away (not shown).
        $this->actingAs($owner)->postJson('/api/v1/fleet/shifts', [
            'driver_id' => $driver->public_id, 'starts_at' => $start->copy()->addHours(14)->toIso8601String(), 'ends_at' => $start->copy()->addHours(18)->toIso8601String(),
        ])->assertCreated();
        $this->actingAs($owner)->postJson('/api/v1/fleet/shifts', [
            'driver_id' => $driver->public_id, 'starts_at' => $start->copy()->addDays(9)->toIso8601String(), 'ends_at' => $start->copy()->addDays(9)->addHours(2)->toIso8601String(),
        ])->assertCreated();

        $this->actingAs($driver->user)->getJson('/api/v1/driver/shifts')->assertOk()
            ->assertJsonPath('data.fleet', 'Kin Express Logistics')
            ->assertJsonPath('data.required', true)
            ->assertJsonPath('data.timezone', 'Africa/Kinshasa')
            ->assertJsonPath('data.on_shift', false)
            ->assertJsonCount(2, 'data.shifts')
            ->assertJsonPath('data.shifts.0.starts_at', $start->copy()->utc()->toIso8601String());

        // At 19:00 the first shift is on.
        Carbon::setTestNow($start->copy()->addHour()->utc());
        $this->actingAs($driver->user)->getJson('/api/v1/driver/shifts')->assertJsonPath('data.on_shift', true);

        // A TastyLife driver has no fleet and no shifts.
        $own = Driver::factory()->readyInGombe()->create();
        $this->actingAs($own->user)->getJson('/api/v1/driver/shifts')->assertOk()
            ->assertJsonPath('data.fleet', null)
            ->assertJsonCount(0, 'data.shifts');
    }

    // --- Cash -------------------------------------------------------------------

    #[Test]
    public function cash_moves_from_a_driver_to_the_fleet_and_on_to_tastylife(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        DriverCashEntry::create([
            'driver_id' => $driver->id, 'kind' => 'collected', 'amount_minor' => 5_000_000, 'currency' => 'CDF',
            'order_id' => Delivery::factory()->carriedBy($driver, DeliveryStage::Delivered)->create()->order_id,
            'occurred_at' => now(), 'created_at' => now(),
        ]);

        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/cash-hand-ins", [
            'amount_minor' => 6_000_000, 'currency' => 'CDF',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(422);

        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/cash-hand-ins", [
            'amount_minor' => 3_000_000, 'currency' => 'CDF', 'note' => 'Evening hand-in',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.fleet_holds_minor', 3_000_000);

        $this->assertSame(2_000_000, (int) DriverCashEntry::query()->where('driver_id', $driver->id)->sum('amount_minor'));

        $this->actingAs($owner)->getJson('/api/v1/fleet/money')->assertOk()
            ->assertJsonPath('data.fleet_holds.0.held_minor', 3_000_000)
            ->assertJsonPath('data.cash_by_driver.0.held_minor', 2_000_000)
            ->assertJsonPath('data.next_payout.0.cash_held_minor', 5_000_000);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/fleets/{$fleet->public_id}/cash-hand-ins", [
            'amount_minor' => 3_000_000, 'currency' => 'CDF',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.held_minor', 0);

        $this->actingAs($this->admin)->getJson("/api/v1/admin/fleets/{$fleet->public_id}/cash")->assertOk()->assertJsonCount(2, 'data.recent');
    }
}
