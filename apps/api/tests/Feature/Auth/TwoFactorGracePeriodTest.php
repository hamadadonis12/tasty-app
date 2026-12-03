<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two-step sign-in required for administrators, with a grace period to turn
 * it on (audit G-69).
 */
final class TwoFactorGracePeriodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['auth.two_factor.required_for_admins' => true]);
    }

    private function adminCreatedDaysAgo(int $days): User
    {
        $user = User::factory()->admin()->create();
        $user->forceFill(['created_at' => now()->subDays($days)])->save();

        return $user->fresh();
    }

    #[Test]
    public function without_a_grace_period_the_console_is_closed_at_once(): void
    {
        config(['auth.two_factor.admin_grace_days' => 0]);
        $admin = $this->adminCreatedDaysAgo(0);

        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')
            ->assertForbidden()->assertJsonPath('error.code', 'TWO_FACTOR_REQUIRED');

        $this->actingAs($admin)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.user.two_factor_required', true)
            ->assertJsonPath('data.user.two_factor_grace_ends_at', null);
    }

    #[Test]
    public function during_the_grace_period_the_console_works_and_says_until_when(): void
    {
        config(['auth.two_factor.admin_grace_days' => 7]);
        $admin = $this->adminCreatedDaysAgo(2);

        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')->assertOk();

        $me = $this->actingAs($admin)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.user.two_factor_required', false);

        $ends = $me->json('data.user.two_factor_grace_ends_at');
        $this->assertNotNull($ends);
        $this->assertTrue(now()->addDays(5)->diffInMinutes($ends, absolute: true) < 2, 'grace ends 7 days after creation');
    }

    #[Test]
    public function after_the_grace_period_the_console_is_closed(): void
    {
        config(['auth.two_factor.admin_grace_days' => 7]);
        $admin = $this->adminCreatedDaysAgo(8);

        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')
            ->assertForbidden()->assertJsonPath('error.code', 'TWO_FACTOR_REQUIRED');
    }

    #[Test]
    public function the_grace_counts_from_the_day_the_rule_was_switched_on_for_older_accounts(): void
    {
        // An administrator of a year ago gets the full grace from the day
        // the rule began, not none at all.
        config([
            'auth.two_factor.admin_grace_days' => 14,
            'auth.two_factor.enforced_from' => now()->subDays(3)->toDateString(),
        ]);
        $admin = $this->adminCreatedDaysAgo(365);

        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')->assertOk();
    }

    #[Test]
    public function the_rule_off_never_blocks_and_never_reports_a_grace(): void
    {
        config(['auth.two_factor.required_for_admins' => false, 'auth.two_factor.admin_grace_days' => 7]);
        $admin = $this->adminCreatedDaysAgo(30);

        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->actingAs($admin)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.user.two_factor_required', false)
            ->assertJsonPath('data.user.two_factor_grace_ends_at', null);
    }
}
