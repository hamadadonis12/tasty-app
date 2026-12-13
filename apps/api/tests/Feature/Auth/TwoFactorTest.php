<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Application\Accounts\Totp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['email' => 'ops@tastylife.test', 'password' => 'correct-horse-battery']);
    }

    /** Turn two-factor on through the API; returns [secret, recovery codes]. */
    private function enable(User $user): array
    {
        $secret = $this->actingAs($user)->postJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery'])->assertCreated()->json('data.secret');

        $codes = $this->actingAs($user)->postJson('/api/v1/auth/two-factor/confirm', [
            'code' => Totp::at($secret, Totp::currentStep()),
        ])->assertOk()->json('data.recovery_codes');

        $this->app['auth']->forgetGuards();

        return [$secret, $codes];
    }

    private function login()
    {
        return $this->postJson('/api/v1/auth/login', [
            'identifier' => 'ops@tastylife.test', 'password' => 'correct-horse-battery', 'device_name' => 'admin-console',
        ]);
    }

    #[Test]
    public function the_implementation_matches_the_rfc_6238_test_vectors(): void
    {
        // RFC 6238 appendix B, SHA-1 key "12345678901234567890", six digits.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        $this->assertSame('287082', Totp::at($secret, Totp::currentStep(59)));
        $this->assertSame('081804', Totp::at($secret, Totp::currentStep(1111111109)));
        $this->assertSame('050471', Totp::at($secret, Totp::currentStep(1111111111)));
        $this->assertSame('005924', Totp::at($secret, Totp::currentStep(1234567890)));
        $this->assertSame('279037', Totp::at($secret, Totp::currentStep(2000000000)));
    }

    #[Test]
    public function setup_gives_a_secret_the_authenticator_app_can_read(): void
    {
        $response = $this->actingAs($this->admin())->postJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery'])->assertCreated();

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $response->json('data.secret'));
        $this->assertStringStartsWith('otpauth://totp/TastyLife%3Aops%40tastylife.test?secret=', $response->json('data.otpauth_uri'));
    }

    #[Test]
    public function it_is_not_on_until_a_code_confirms_it(): void
    {
        $user = $this->admin();
        $this->actingAs($user)->postJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery'])->assertCreated();
        $this->actingAs($user)->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $this->app['auth']->forgetGuards();

        // An abandoned setup does not lock anyone out.
        $this->login()->assertOk()->assertJsonStructure(['data' => ['token']]);
    }

    #[Test]
    public function the_secret_is_encrypted_at_rest_and_never_returned_afterwards(): void
    {
        $user = $this->admin();
        [$secret] = $this->enable($user);

        $raw = \DB::table('users')->where('id', $user->id)->value('two_factor_secret');
        $this->assertStringNotContainsString($secret, (string) $raw);
        $this->assertArrayNotHasKey('two_factor_secret', $user->fresh()->toArray());
        $this->actingAs($user->fresh())->getJson('/api/v1/auth/me')->assertJsonPath('data.user.two_factor_enabled', true);
    }

    #[Test]
    public function with_it_on_a_password_alone_earns_a_challenge_not_a_token(): void
    {
        [$secret] = $this->enable($this->admin());

        $first = $this->login()->assertOk()->assertJsonPath('data.two_factor_required', true)->assertJsonMissingPath('data.token');

        $this->travel(31)->seconds();

        $this->postJson('/api/v1/auth/login/two-factor', [
            'challenge' => $first->json('data.challenge'),
            'code' => Totp::at($secret, Totp::currentStep()),
        ])->assertOk()->assertJsonStructure(['data' => ['token', 'user']]);
    }

    #[Test]
    public function a_code_cannot_be_used_twice(): void
    {
        $user = $this->admin();
        [$secret] = $this->enable($user);
        $this->travel(31)->seconds();
        $code = Totp::at($secret, Totp::currentStep());

        $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => $this->login()->json('data.challenge'), 'code' => $code])->assertOk();
        $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => $this->login()->json('data.challenge'), 'code' => $code])->assertStatus(422);
    }

    #[Test]
    public function setting_it_up_needs_the_password_so_a_stolen_session_cannot(): void
    {
        $user = $this->admin();

        // Audit NF-005: someone holding only a token cannot attach their
        // own authenticator and lock the owner out.
        $this->actingAs($user)->postJson('/api/v1/auth/two-factor', ['password' => 'guess'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['password']]]);
        $this->actingAs($user)->postJson('/api/v1/auth/two-factor')->assertStatus(422);

        $this->assertNull($user->fresh()->two_factor_secret);
    }

    #[Test]
    public function a_stolen_token_cannot_keep_testing_passwords(): void
    {
        // Review L2: only the general 120-a-minute limit applied.
        $user = $this->admin();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->postJson('/api/v1/auth/two-factor', ['password' => "guess-{$i}"])->assertStatus(422);
        }

        $this->actingAs($user)->postJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery'])
            ->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    #[Test]
    public function with_it_on_the_answer_does_not_say_whether_the_password_was_right(): void
    {
        $user = $this->admin();
        $this->enable($user);
        $user = $user->fresh();

        $right = $this->actingAs($user)->postJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery'])->assertStatus(422);
        $wrong = $this->actingAs($user)->postJson('/api/v1/auth/two-factor', ['password' => 'guess'])->assertStatus(422);

        $this->assertSame($right->json('error.details'), $wrong->json('error.details'));
    }

    #[Test]
    public function four_wrong_codes_still_leave_a_fifth_try(): void
    {
        [$secret] = $this->enable($this->admin());
        $challenge = $this->login()->json('data.challenge');

        // Audit NF-015: the count is now an atomic counter; the limit is
        // still five tries, and the fifth may be the right one.
        foreach (range(1, 4) as $_) {
            $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422);
        }

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => $challenge, 'code' => Totp::at($secret, Totp::currentStep())])
            ->assertOk();
    }

    #[Test]
    public function five_wrong_codes_send_you_back_to_the_password(): void
    {
        [$secret] = $this->enable($this->admin());
        $challenge = $this->login()->json('data.challenge');

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422);
        }

        // Past the per-minute sign-in limit, so only the challenge rule is in play.
        $this->travel(61)->seconds();

        $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => $challenge, 'code' => Totp::at($secret, Totp::currentStep())])
            ->assertUnauthorized();
    }

    #[Test]
    public function a_recovery_code_works_once(): void
    {
        [, $codes] = $this->enable($this->admin());
        $this->assertCount(8, $codes);

        $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => $this->login()->json('data.challenge'), 'code' => $codes[0]])->assertOk();
        $this->postJson('/api/v1/auth/login/two-factor', ['challenge' => $this->login()->json('data.challenge'), 'code' => $codes[0]])->assertStatus(422);
    }

    #[Test]
    public function turning_it_off_needs_the_password_and_a_code(): void
    {
        $user = $this->admin();
        [$secret] = $this->enable($user);
        $this->travel(31)->seconds();

        $this->actingAs($user)->deleteJson('/api/v1/auth/two-factor', ['password' => 'wrong', 'code' => Totp::at($secret, Totp::currentStep())])->assertStatus(422);
        $this->actingAs($user)->deleteJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery', 'code' => Totp::at($secret, Totp::currentStep())])->assertNoContent();

        $this->assertFalse($user->fresh()->hasTwoFactor());
    }

    #[Test]
    public function when_required_an_admin_without_it_can_only_set_it_up(): void
    {
        config(['auth.two_factor.required_for_admins' => true]);
        $user = $this->admin();

        $this->actingAs($user)->getJson('/api/v1/admin/dashboard')
            ->assertForbidden()->assertJsonPath('error.code', 'TWO_FACTOR_REQUIRED');

        $this->enable($user);

        $response = $this->actingAs($user->fresh())->getJson('/api/v1/admin/dashboard')->assertOk();

        // Fourteen days of trend for the overview chart, today included.
        $this->assertCount(14, $response->json('data.trend'));
        $this->assertIsArray($response->json('data.top_restaurants'));
    }

    #[Test]
    public function the_requirement_is_on_by_default_outside_local_and_testing(): void
    {
        $config = require config_path('auth.php');
        $this->assertFalse($config['two_factor']['required_for_admins'], 'testing should default to off');

        putenv('APP_ENV=production');
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';

        try {
            $config = require config_path('auth.php');
            $this->assertTrue($config['two_factor']['required_for_admins']);
        } finally {
            putenv('APP_ENV=testing');
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
        }
    }

    #[Test]
    public function outside_local_and_testing_the_setting_cannot_switch_it_off_or_delay_it(): void
    {
        // Staging report, security checks: mandatory for every administrator.
        foreach (['staging', 'production'] as $environment) {
            putenv("APP_ENV={$environment}");
            putenv('TWO_FACTOR_REQUIRED_FOR_ADMINS=false');
            putenv('TWO_FACTOR_ADMIN_GRACE_DAYS=30');
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $environment;
            $_ENV['TWO_FACTOR_REQUIRED_FOR_ADMINS'] = $_SERVER['TWO_FACTOR_REQUIRED_FOR_ADMINS'] = 'false';
            $_ENV['TWO_FACTOR_ADMIN_GRACE_DAYS'] = $_SERVER['TWO_FACTOR_ADMIN_GRACE_DAYS'] = '30';

            try {
                $config = require config_path('auth.php');
                $this->assertTrue($config['two_factor']['required_for_admins'], "{$environment}: the setting switched it off");
                $this->assertSame(0, $config['two_factor']['admin_grace_days'], "{$environment}: a grace period delayed it");
            } finally {
                putenv('APP_ENV=testing');
                putenv('TWO_FACTOR_REQUIRED_FOR_ADMINS');
                putenv('TWO_FACTOR_ADMIN_GRACE_DAYS');
                $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
                unset($_ENV['TWO_FACTOR_REQUIRED_FOR_ADMINS'], $_SERVER['TWO_FACTOR_REQUIRED_FOR_ADMINS'], $_ENV['TWO_FACTOR_ADMIN_GRACE_DAYS'], $_SERVER['TWO_FACTOR_ADMIN_GRACE_DAYS']);
            }
        }

        // Local and testing may still switch it off, for the demo.
        $config = require config_path('auth.php');
        $this->assertFalse($config['two_factor']['required_for_admins']);
    }

    #[Test]
    public function an_administrator_without_it_is_sent_to_set_it_up_at_sign_in(): void
    {
        config(['auth.two_factor.required_for_admins' => true, 'auth.two_factor.admin_grace_days' => 0]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('data.user.two_factor_required', true)
            ->assertJsonPath('data.user.two_factor_enabled', false);
        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')
            ->assertStatus(403)->assertJsonPath('error.code', 'TWO_FACTOR_REQUIRED');
    }
}
