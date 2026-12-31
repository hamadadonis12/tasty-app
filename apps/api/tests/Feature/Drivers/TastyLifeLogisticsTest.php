<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Application\Drivers\Fleets;
use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Role;
use App\Models\City;
use App\Models\Driver;
use App\Models\FleetMember;
use App\Models\FleetPartner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * TastyLife's own logistics team runs the logistics portal as "TastyLife
 * Logistics": its portal shows every TastyLife driver of its city, while the
 * drivers stay TastyLife's (their pay and cash do not move).
 */
final class TastyLifeLogisticsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();
        $this->admin = User::factory()->adminWith(AdminRole::SuperAdmin)->create();
    }

    private function city(): City
    {
        return City::query()->where('is_default', true)->firstOrFail();
    }

    /** @return array{0: FleetPartner, 1: User} */
    private function logistics(): array
    {
        $house = FleetPartner::tastyLifeIn((int) $this->city()->id);
        $this->assertNotNull($house);
        $login = User::factory()->withRole(Role::FleetManager)->create();
        FleetMember::create(['fleet_partner_id' => $house->id, 'user_id' => $login->id, 'role' => FleetMember::OWNER]);

        return [$house, $login];
    }

    #[Test]
    public function every_city_has_one_tastylife_logistics_company(): void
    {
        $first = FleetPartner::tastyLifeIn((int) $this->city()->id);
        $again = FleetPartner::tastyLifeIn((int) $this->city()->id);

        $this->assertNotNull($first);
        $this->assertTrue($first->isTastyLife());
        $this->assertSame($first->id, $again?->id);
        $this->assertSame(1, FleetPartner::query()->where('city_id', $this->city()->id)->where('is_tastylife', true)->count());
        $this->assertNull(FleetPartner::tastyLifeIn(999999));
    }

    #[Test]
    public function its_portal_shows_every_tastylife_driver_and_no_company_driver(): void
    {
        [, $login] = $this->logistics();
        $ours = Driver::factory()->readyInGombe()->create();
        $other = app(Fleets::class)->create(['name' => 'Kin Express Logistics', 'city_id' => $this->city()->public_id], $this->admin);
        $theirs = Driver::factory()->readyInGombe()->create();
        $theirs->forceFill(['managed_by' => 'fleet', 'fleet_partner_id' => $other->id])->save();

        $this->actingAs($login)->getJson('/api/v1/fleet/me')->assertOk()
            ->assertJsonPath('data.fleet.is_tastylife', true)
            ->assertJsonPath('data.fleet.drivers', 1);

        $list = $this->actingAs($login)->getJson('/api/v1/fleet/drivers')->assertOk()
            ->assertJsonPath('data.summary.drivers', 1);
        $this->assertStringContainsString($ours->public_id, $list->getContent());
        $this->assertStringNotContainsString($theirs->public_id, $list->getContent());

        $this->actingAs($login)->getJson("/api/v1/fleet/drivers/{$ours->public_id}")->assertOk();
        $this->actingAs($login)->getJson("/api/v1/fleet/drivers/{$theirs->public_id}")->assertNotFound();

        $live = $this->actingAs($login)->getJson('/api/v1/fleet/live')->assertOk()->assertJsonPath('data.counts.drivers', 1);
        $this->assertStringNotContainsString($theirs->public_id, $live->getContent());
        $this->actingAs($login)->getJson('/api/v1/fleet/money')->assertOk();
        $this->actingAs($login)->getJson('/api/v1/fleet/shifts')->assertOk();

        // The driver is still TastyLife's own.
        $this->assertSame('tastylife', $ours->fresh()->managed_by);
        $this->assertNull($ours->fresh()->fleet_partner_id);
    }

    #[Test]
    public function a_paused_tastylife_driver_gets_no_orders_until_resumed(): void
    {
        [, $login] = $this->logistics();
        $driver = Driver::factory()->readyInGombe()->create();

        $this->actingAs($login)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/pause", ['reason' => 'No helmet'])->assertOk();
        $this->assertFalse($driver->fresh()->worksForDispatch());
        $this->actingAs($login)->getJson('/api/v1/fleet/drivers')->assertOk()->assertJsonPath('data.drivers.0.status', 'paused');
        $this->actingAs($driver->user)->getJson('/api/v1/driver/profile')->assertOk()->assertJsonPath('data.company.paused', true);

        $this->actingAs($login)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/resume")->assertOk();
        $this->assertTrue($driver->fresh()->worksForDispatch());
    }

    #[Test]
    public function the_driver_app_looks_the_same_for_an_unpaused_tastylife_driver(): void
    {
        $this->logistics();
        $driver = Driver::factory()->readyInGombe()->create();

        $this->actingAs($driver->user)->getJson('/api/v1/driver/profile')->assertOk()->assertJsonPath('data.company', null);
    }

    #[Test]
    public function it_cannot_let_a_tastylife_driver_go(): void
    {
        [, $login] = $this->logistics();
        $driver = Driver::factory()->readyInGombe()->create();

        $this->actingAs($login)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/release", ['reason' => 'Left'])->assertStatus(422);
        $this->assertSame('tastylife', $driver->fresh()->managed_by);
    }

    #[Test]
    public function moving_a_driver_to_tastylife_logistics_keeps_them_tastylife_s(): void
    {
        [$house] = $this->logistics();
        $other = app(Fleets::class)->create(['name' => 'Kin Express Logistics', 'city_id' => $this->city()->public_id], $this->admin);
        $driver = Driver::factory()->readyInGombe()->create();
        $driver->forceFill(['managed_by' => 'fleet', 'fleet_partner_id' => $other->id])->save();

        $this->actingAs($this->admin)->postJson("/api/v1/admin/fleets/{$house->public_id}/drivers", [
            'driver_id' => $driver->public_id, 'reason' => 'Back to our own team',
        ])->assertOk();

        $this->assertSame('tastylife', $driver->fresh()->managed_by);
        $this->assertNull($driver->fresh()->fleet_partner_id);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/fleets/{$house->public_id}")->assertOk()
            ->assertJsonPath('data.is_tastylife', true)
            ->assertJsonPath('data.drivers', 1);
    }
}
