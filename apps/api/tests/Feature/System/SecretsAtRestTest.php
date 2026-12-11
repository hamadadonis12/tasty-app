<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Accounts\Totp;
use App\Application\Partners\PartnerApps;
use App\Casts\EncryptedText;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every secret the API keeps is hashed or encrypted at rest (tracker G-71,
 * the owner's security review; docs/security/encryption.md).
 */
final class SecretsAtRestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function passwords_are_hashed_with_argon2id_in_production_and_old_hashes_are_upgraded_at_sign_in(): void
    {
        // The setting production runs with (tests use fast bcrypt).
        $this->assertSame('argon2id', $this->productionDriver());

        $user = User::factory()->owner()->create(['email' => 'owner@example.test', 'password' => 'correct-horse-battery']);
        $this->assertStringStartsWith('$2y$', (string) DB::table('users')->where('id', $user->id)->value('password'));

        config(['hashing.driver' => 'argon2id', 'hashing.argon' => ['memory' => 1024, 'threads' => 1, 'time' => 1, 'verify' => false]]);
        Hash::forgetDrivers();

        $this->postJson('/api/v1/auth/login', ['identifier' => 'owner@example.test', 'password' => 'correct-horse-battery', 'device_name' => 'test'])
            ->assertOk();

        $stored = (string) DB::table('users')->where('id', $user->id)->value('password');
        $this->assertStringStartsWith('$argon2id$', $stored);
        $this->assertTrue(Hash::check('correct-horse-battery', $stored));

        // And the new hash signs in again.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['identifier' => 'owner@example.test', 'password' => 'correct-horse-battery', 'device_name' => 'test'])
            ->assertOk();
    }

    #[Test]
    public function two_step_secrets_are_encrypted_and_recovery_codes_hashed(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'correct-horse-battery']);
        $secret = $this->actingAs($admin)->postJson('/api/v1/auth/two-factor', ['password' => 'correct-horse-battery'])->assertCreated()->json('data.secret');
        $codes = $this->actingAs($admin)->postJson('/api/v1/auth/two-factor/confirm', ['code' => Totp::at($secret, Totp::currentStep())])
            ->assertOk()->json('data.recovery_codes');

        $row = DB::table('users')->where('id', $admin->id)->first();
        $this->assertTrue(EncryptedText::looksEncrypted((string) $row->two_factor_secret));
        $this->assertStringNotContainsString($secret, (string) $row->two_factor_secret);

        // Encrypted, and what is inside is hashes, not the codes.
        $this->assertTrue(EncryptedText::looksEncrypted((string) $row->two_factor_recovery_codes));
        $inside = (string) json_encode($admin->fresh()?->two_factor_recovery_codes);
        foreach ($codes as $code) {
            $this->assertStringNotContainsString((string) $code, $inside);
        }
    }

    #[Test]
    public function partner_keys_are_stored_as_sha256_and_sign_in_tokens_as_hashes(): void
    {
        $admin = User::factory()->admin()->create();
        $app = app(PartnerApps::class)->create(['name' => 'Partner', 'scopes' => ['orders:read'], 'platform_wide' => true], $admin);
        $issued = app(PartnerApps::class)->issueKey($app, 'main', $admin);

        $stored = DB::table('partner_api_keys')->where('id', $issued['model']->id)->first();
        $this->assertSame(hash('sha256', $issued['key']), $stored->key_hash);
        $this->assertStringNotContainsString($issued['key'], (string) json_encode($stored));

        $token = $admin->createToken('test')->plainTextToken;
        [, $secret] = explode('|', $token, 2);
        $this->assertSame(hash('sha256', $secret), DB::table('personal_access_tokens')->value('token'));
    }

    private function productionDriver(): string
    {
        $saved = getenv('HASH_DRIVER');
        putenv('HASH_DRIVER');
        unset($_ENV['HASH_DRIVER'], $_SERVER['HASH_DRIVER']);

        try {
            return (string) (require base_path('config/hashing.php'))['driver'];
        } finally {
            if ($saved !== false) {
                putenv("HASH_DRIVER={$saved}");
                $_ENV['HASH_DRIVER'] = $_SERVER['HASH_DRIVER'] = $saved;
            }
        }
    }
}
