<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Features\FeatureFlags;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class FeatureFlagTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function flags(): FeatureFlags
    {
        return app(FeatureFlags::class);
    }

    #[Test]
    public function an_unknown_flag_is_off(): void
    {
        $this->assertFalse($this->flags()->active('no-such-thing', User::factory()->create()));
    }

    #[Test]
    public function a_partial_rollout_is_a_stable_slice_that_only_grows(): void
    {
        $users = User::factory()->count(200)->create();

        config(['features.flags.push-notifications.rollout_percent' => 20]);
        $at20 = $users->filter(fn ($u) => $this->flags()->active('push-notifications', $u))->pluck('id');

        config(['features.flags.push-notifications.rollout_percent' => 50]);
        $at50 = $users->filter(fn ($u) => $this->flags()->active('push-notifications', $u))->pluck('id');

        // Roughly the share asked for...
        $this->assertGreaterThan(15, $at20->count());
        $this->assertLessThan(70, $at20->count());
        // ...and nobody who had it loses it as the rollout widens.
        $this->assertSame([], $at20->diff($at50)->values()->all());
        $this->assertGreaterThan($at20->count(), $at50->count());
    }

    #[Test]
    public function guests_only_get_a_feature_that_is_fully_rolled_out(): void
    {
        config(['features.flags.driver-self-signup.rollout_percent' => 99]);
        $this->assertFalse($this->flags()->active('driver-self-signup'));

        config(['features.flags.driver-self-signup.rollout_percent' => 100]);
        $this->assertTrue($this->flags()->active('driver-self-signup'));
    }

    #[Test]
    public function switching_a_feature_off_takes_its_routes_away_at_once(): void
    {
        $admin = User::factory()->admin()->create();
        $this->postJson('/api/v1/driver/signup', [])->assertStatus(422);

        $this->actingAs($admin)->putJson('/api/v1/admin/features/driver-self-signup', [
            'override' => 'off', 'reason' => 'Signup spam',
        ])->assertOk()->assertJsonPath('data.override', 'off');
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/driver/signup', [])->assertNotFound();

        $this->actingAs($admin)->putJson('/api/v1/admin/features/driver-self-signup', [
            'override' => null, 'reason' => 'Fixed',
        ])->assertOk()->assertJsonPath('data.override', null);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/driver/signup', [])->assertStatus(422);
    }

    #[Test]
    public function an_override_needs_a_reason_and_is_audited(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->putJson('/api/v1/admin/features/push-notifications', ['override' => 'off'])
            ->assertStatus(422);

        $this->actingAs($admin)->putJson('/api/v1/admin/features/push-notifications', ['override' => 'off', 'reason' => 'FCM outage'])
            ->assertOk();

        $entry = AuditLog::where('action', 'feature.override')->sole();
        $this->assertSame('FCM outage', $entry->reason);
        $this->assertSame('off', $entry->after['override']);
    }

    #[Test]
    public function only_administrators_with_the_permission_see_or_change_flags(): void
    {
        $dispatcher = User::factory()->create();
        $dispatcher->givePermissionTo('admin.dispatch.view');

        $this->actingAs($dispatcher)->getJson('/api/v1/admin/features')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/v1/admin/features')
            ->assertOk()->assertJsonFragment(['name' => 'mobile-money-payments']);
    }
}
