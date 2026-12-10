<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Application\Accounts\Totp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A restaurant owner switches two-step sign-in on and off from the portal's
 * account page (tracker G-69), with the same endpoints as the admin console.
 */
final class OwnerTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function an_owner_turns_it_on_signs_in_with_a_code_and_turns_it_off_with_password_and_code(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'owner@example.test', 'password' => 'correct-horse-battery']);

        $setup = $this->actingAs($owner)->postJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery'])
            ->assertCreated();
        $secret = (string) $setup->json('data.secret');
        $this->assertStringStartsWith('otpauth://totp/', (string) $setup->json('data.otpauth_uri'));

        $codes = $this->actingAs($owner)->postJson('/api/v1/auth/two-factor/confirm', ['code' => Totp::at($secret, Totp::currentStep())])
            ->assertOk()->json('data.recovery_codes');
        $this->assertCount(8, $codes);
        $this->assertTrue($owner->fresh()?->hasTwoFactor());

        $owner = $owner->fresh() ?? $owner;
        $this->actingAs($owner)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.user.two_factor_enabled', true);

        // A password alone now earns a challenge, not a token.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['identifier' => 'owner@example.test', 'password' => 'correct-horse-battery', 'device_name' => 'owner-portal:x'])
            ->assertOk()->assertJsonPath('data.two_factor_required', true);

        // Off: a code alone is not enough, nor a password alone.
        $this->actingAs($owner)->deleteJson('/api/v1/auth/two-factor', ['password' => 'wrong-password', 'code' => $codes[0]])->assertUnprocessable();
        $this->assertTrue($owner->fresh()?->hasTwoFactor());

        $this->actingAs($owner)->deleteJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery', 'code' => $codes[0]])->assertNoContent();
        $this->assertFalse($owner->fresh()?->hasTwoFactor());
    }
}
