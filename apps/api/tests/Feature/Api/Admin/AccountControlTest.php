<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stopping an account without touching the database (audit NF-006).
 */
final class AccountControlTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();
    }

    private function asAdmin(): self
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->admin);
    }

    #[Test]
    public function an_owner_can_be_suspended_and_every_session_ends_at_once(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'leaving@burgerlab.test']);
        $token = $owner->createToken('owner-portal:x')->plainTextToken;

        $this->asAdmin()->postJson("/api/v1/admin/accounts/{$owner->public_id}/suspend", ['reason' => 'Left the company'])
            ->assertOk()
            ->assertJsonPath('data.suspended', true);

        $this->forgetAuthenticatedUser();
        $this->withToken($token)->getJson('/api/v1/owner/restaurants')->assertStatus(401);

        $this->assertSame('Left the company', AuditLog::where('action', 'account.suspended')->sole()->reason);
    }

    #[Test]
    public function a_suspended_account_can_be_reinstated(): void
    {
        $owner = User::factory()->owner()->create();
        $owner->suspend('Mistake');

        $this->asAdmin()->postJson("/api/v1/admin/accounts/{$owner->public_id}/reinstate", ['reason' => 'Cleared'])
            ->assertOk()
            ->assertJsonPath('data.suspended', false);
    }

    #[Test]
    public function signing_someone_out_everywhere_revokes_every_token(): void
    {
        $owner = User::factory()->owner()->create();
        $owner->createToken('a');
        $owner->createToken('b');

        $this->asAdmin()->postJson("/api/v1/admin/accounts/{$owner->public_id}/sign-out-everywhere", ['reason' => 'Laptop stolen'])
            ->assertNoContent();

        $this->assertSame(0, $owner->tokens()->count());
    }

    #[Test]
    public function two_step_login_can_be_reset_for_someone_who_lost_their_phone(): void
    {
        $owner = User::factory()->owner()->create();
        $owner->forceFill(['two_factor_secret' => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', 'two_factor_confirmed_at' => now()])->save();

        $this->asAdmin()->postJson("/api/v1/admin/accounts/{$owner->public_id}/two-factor/reset", ['reason' => 'Lost phone'])
            ->assertNoContent();

        $this->assertFalse($owner->fresh()->hasTwoFactor());
        $this->assertSame(1, AuditLog::where('action', 'account.two_factor_reset')->count());
    }

    #[Test]
    public function every_action_needs_a_reason(): void
    {
        $owner = User::factory()->owner()->create();

        $this->asAdmin()->postJson("/api/v1/admin/accounts/{$owner->public_id}/suspend", [])
            ->assertStatus(422);

        $this->assertFalse($owner->fresh()->isSuspended());
    }

    #[Test]
    public function an_administrator_cannot_act_on_their_own_account(): void
    {
        $this->asAdmin()->postJson("/api/v1/admin/accounts/{$this->admin->public_id}/suspend", ['reason' => 'Oops'])
            ->assertStatus(403);
    }

    #[Test]
    public function administrators_can_be_added_and_removed(): void
    {
        $created = $this->asAdmin()->postJson('/api/v1/admin/administrators', [
            'name' => 'Second Admin', 'email' => 'Second@TastyLife.test',
        ])->assertCreated()->assertJsonPath('data.role', 'tastylife_admin');

        $second = User::where('public_id', $created->json('data.id'))->sole();
        $this->assertSame('second@tastylife.test', $second->email);

        $this->asAdmin()->deleteJson("/api/v1/admin/administrators/{$second->public_id}", ['reason' => 'Contract ended'])
            ->assertNoContent();

        $this->assertFalse($second->fresh()->isAdmin());
    }

    #[Test]
    public function owners_and_drivers_cannot_use_any_of_this(): void
    {
        $owner = User::factory()->owner()->create();
        $other = User::factory()->owner()->create();

        $this->forgetAuthenticatedUser();
        $this->actingAs($owner)->postJson("/api/v1/admin/accounts/{$other->public_id}/suspend", ['reason' => 'Rival'])
            ->assertStatus(403);
        $this->actingAs($owner)->getJson('/api/v1/admin/accounts?search=burger')->assertStatus(403);

        $this->assertFalse($other->fresh()->isSuspended());
    }

    #[Test]
    public function accounts_can_be_found_by_email(): void
    {
        User::factory()->owner()->create(['email' => 'find.me@burgerlab.test']);

        $this->asAdmin()->getJson('/api/v1/admin/accounts?search=find.me')
            ->assertOk()
            ->assertJsonPath('data.0.email', 'find.me@burgerlab.test');
    }

    #[Test]
    public function watching_the_live_map_is_audited_once_not_on_every_refresh(): void
    {
        foreach (range(1, 6) as $_) {
            $this->asAdmin()->getJson('/api/v1/admin/drivers/live-locations')->assertOk();
        }

        // Audit AP-01: one entry, not one per ten-second refresh.
        $this->assertSame(1, AuditLog::where('action', 'drivers.live_location.view')->count());

        $this->travel(11)->minutes();
        $this->asAdmin()->getJson('/api/v1/admin/drivers/live-locations')->assertOk();
        $this->assertSame(2, AuditLog::where('action', 'drivers.live_location.view')->count());
    }

    #[Test]
    public function a_driver_is_found_by_the_email_they_gave_and_never_shown_a_placeholder(): void
    {
        // PR #53 review, finding 7.
        $user = User::factory()->create(['name' => 'Patrick Mbuyi', 'email' => 'driver-123@drivers.tastylife.invalid']);
        $user->assignRole('driver');
        Driver::factory()->create(['user_id' => $user->id, 'contact_email' => 'patrick@example.test']);

        $found = $this->asAdmin()->getJson('/api/v1/admin/accounts?search=PATRICK@example')->assertOk();

        $this->assertSame([$user->public_id], array_column($found->json('data'), 'id'));
        $this->assertNull($found->json('data.0.email'));
        $this->assertSame('patrick@example.test', $found->json('data.0.contact_email'));
    }
}
