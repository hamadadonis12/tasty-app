<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Application\Drivers\Fleets;
use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Role;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\FleetDriverInvite;
use App\Models\FleetMember;
use App\Models\FleetPartner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Adding a driver from the logistics portal (portal redesign, Dec 2026): by
 * name, phone and vehicle, before the driver has the app. They join the
 * company the moment they sign up with that number.
 */
final class FleetDriverInvitesTest extends TestCase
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

    /** @return array{0: FleetPartner, 1: User} */
    private function company(string $name = 'Kin Express'): array
    {
        $city = City::query()->where('is_default', true)->firstOrFail();
        $fleet = app(Fleets::class)->create(['name' => $name, 'city_id' => $city->public_id], $this->admin);
        $login = User::factory()->withRole(Role::FleetManager)->create();
        FleetMember::create(['fleet_partner_id' => $fleet->id, 'user_id' => $login->id, 'role' => FleetMember::OWNER]);

        return [$fleet, $login];
    }

    private function signUp(string $phone): Driver
    {
        $begun = $this->postJson('/api/v1/driver/signup', [
            'name' => 'Trésor Kabeya', 'phone' => $phone,
            'password' => 'a-long-password-42', 'password_confirmation' => 'a-long-password-42',
            'vehicle' => ['type' => 'moto', 'plate' => 'KN 6612 BC'],
        ])->assertStatus(202);

        $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => $phone, 'code' => $begun->json('data.code'), 'device_name' => 'driver-app',
            'application_id' => $begun->json('data.application_id'),
        ])->assertCreated();

        return Driver::query()->where('user_id', User::wherePhone($phone)->value('id'))->sole();
    }

    #[Test]
    public function a_company_adds_a_driver_who_has_no_app_yet_and_they_join_when_they_sign_up(): void
    {
        [$fleet, $owner] = $this->company();

        $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', [
            'name' => 'Trésor Kabeya', 'phone' => '0815540193', 'vehicle_type' => 'moto', 'plate' => 'kn 6612 bc',
        ])->assertCreated()->assertJsonPath('data.joined', false)->assertJsonPath('data.invite.plate', 'KN 6612 BC');

        $this->actingAs($owner)->getJson('/api/v1/fleet/driver-invites')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.phone', '+243815540193');

        $driver = $this->signUp('+243815540193');

        $this->assertSame('fleet', $driver->managed_by);
        $this->assertSame((int) $fleet->id, (int) $driver->getAttribute('fleet_partner_id'));
        $this->assertSame((int) $fleet->city_id, (int) $driver->getAttribute('city_id'));
        $invite = FleetDriverInvite::sole();
        $this->assertNotNull($invite->joined_at);
        $this->assertSame((int) $driver->id, (int) $invite->getAttribute('driver_id'));
        $this->actingAs($owner)->getJson('/api/v1/fleet/driver-invites')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function someone_already_signed_up_joins_at_once(): void
    {
        [$fleet, $owner] = $this->company();
        $new = Driver::factory()->create();

        $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', [
            'name' => 'Already here', 'phone' => (string) $new->user->phone, 'vehicle_type' => 'car',
        ])->assertCreated()->assertJsonPath('data.joined', true)->assertJsonPath('data.driver_id', $new->public_id);

        $this->assertSame((int) $fleet->id, (int) $new->fresh()->getAttribute('fleet_partner_id'));
        $this->assertSame(0, FleetDriverInvite::count());
    }

    #[Test]
    public function one_number_waits_for_one_company_only(): void
    {
        [, $owner] = $this->company();
        [, $other] = $this->company('Rapido Kin');
        $body = ['name' => 'Trésor', 'phone' => '0815540193', 'vehicle_type' => 'moto'];

        $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', $body)->assertCreated();
        $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', $body)->assertStatus(422)
            ->assertJsonFragment(['You already added this driver. They join as soon as they sign up in the driver app.']);
        $this->actingAs($other)->postJson('/api/v1/fleet/driver-invites', $body)->assertStatus(422)
            ->assertJsonFragment(['Another delivery company already added this driver.']);
        $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', ['name' => 'X', 'phone' => 'abc', 'vehicle_type' => 'moto'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', ['name' => 'Xy', 'phone' => '0815540194', 'vehicle_type' => 'plane'])->assertStatus(422);
    }

    #[Test]
    public function a_taken_back_invite_or_a_paused_company_does_not_get_the_driver(): void
    {
        [, $owner] = $this->company();
        $id = $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', [
            'name' => 'Trésor', 'phone' => '0815540193', 'vehicle_type' => 'moto',
        ])->json('data.invite.id');

        [, $other] = $this->company('Rapido Kin');
        $this->actingAs($other)->deleteJson("/api/v1/fleet/driver-invites/{$id}")->assertNotFound();
        $this->actingAs($owner)->deleteJson("/api/v1/fleet/driver-invites/{$id}")->assertNoContent();
        $this->actingAs($owner)->deleteJson("/api/v1/fleet/driver-invites/{$id}")->assertStatus(422);

        $this->assertSame('tastylife', $this->signUp('+243815540193')->managed_by);

        [$paused, $pausedOwner] = $this->company('Moto Express');
        $this->actingAs($pausedOwner)->postJson('/api/v1/fleet/driver-invites', [
            'name' => 'Gloire', 'phone' => '0815540195', 'vehicle_type' => 'moto',
        ])->assertCreated();
        $paused->forceFill(['status' => 'suspended', 'suspended_at' => now(), 'suspended_reason' => 'Test'])->save();

        $this->assertSame('tastylife', $this->signUp('+243815540195')->managed_by);
    }

    #[Test]
    public function a_company_sends_papers_for_its_own_driver_only(): void
    {
        Storage::fake('documents');
        [$fleet, $owner] = $this->company();
        $mine = Driver::factory()->create();
        $mine->forceFill(['managed_by' => 'fleet', 'fleet_partner_id' => $fleet->id])->save();
        $theirs = Driver::factory()->create();

        $this->actingAs($owner)->post("/api/v1/fleet/drivers/{$mine->public_id}/documents", [
            'type' => 'licence', 'file' => UploadedFile::fake()->image('licence.jpg'), 'expires_on' => now()->addYear()->format('Y-m-d'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->assertSame(1, DriverDocument::query()->where('driver_id', $mine->id)->count());

        $this->actingAs($owner)->post("/api/v1/fleet/drivers/{$theirs->public_id}/documents", [
            'type' => 'licence', 'file' => UploadedFile::fake()->image('licence.jpg'),
        ], ['Accept' => 'application/json'])->assertNotFound();
    }
}
