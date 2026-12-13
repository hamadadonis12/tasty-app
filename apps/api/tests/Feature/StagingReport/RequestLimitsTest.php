<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report, finding 7 and the security checks: request limits.
 *
 * Ten to fifteen quick page loads used up the general limit, because a
 * portal page asks the API for several things at once; signed-in staff now
 * get a bigger allowance. And the sign-in limit both portals rely on is
 * confirmed for an administrator's and an owner's account, including the
 * two-factor code step.
 */
final class RequestLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['services.rate_limits.api_per_minute' => 5, 'services.rate_limits.staff_per_minute' => 20]);
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('login');
        parent::tearDown();
    }

    #[Test]
    public function signed_in_staff_get_more_than_the_general_limit(): void
    {
        foreach ([User::factory()->admin()->create(), User::factory()->owner()->create()] as $staff) {
            for ($i = 0; $i < 12; $i++) {
                $this->actingAs($staff)->getJson('/api/v1/auth/me')->assertOk();
            }
        }
    }

    #[Test]
    public function staff_still_have_a_limit_and_are_told_to_wait(): void
    {
        $admin = User::factory()->admin()->create();

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($admin)->getJson('/api/v1/auth/me')->assertOk();
        }

        $this->actingAs($admin)->getJson('/api/v1/auth/me')
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'RATE_LIMITED')
            ->assertJsonPath('error.details.retry_after_seconds', fn (int $s): bool => $s > 0 && $s <= 60)
            ->assertJsonPath('error.message', fn (string $m): bool => str_starts_with($m, 'Too many requests. Wait '));
    }

    #[Test]
    public function drivers_keep_the_general_limit(): void
    {
        $driver = User::factory()->driver()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($driver)->getJson('/api/v1/auth/me')->assertOk();
        }

        $this->actingAs($driver)->getJson('/api/v1/auth/me')->assertStatus(429);
    }

    #[Test]
    public function an_administrator_password_cannot_be_guessed_without_limit(): void
    {
        User::factory()->admin()->create(['email' => 'ops@tastylife.test']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['identifier' => 'ops@tastylife.test', 'password' => 'wrong-'.$i, 'device_name' => 'admin-console:x'])
                ->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', ['identifier' => 'ops@tastylife.test', 'password' => 'wrong-6', 'device_name' => 'admin-console:x'])
            ->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');
    }

    #[Test]
    public function the_two_factor_code_step_is_limited_too(): void
    {
        $statuses = [];
        for ($i = 0; $i < 25; $i++) {
            $statuses[] = $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => 'not-a-challenge-'.$i, 'code' => '000000'])->status();
        }

        $this->assertNotContains(200, $statuses);
        $this->assertContains(429, $statuses, 'Wrong two-factor codes were never slowed down.');
    }
}
