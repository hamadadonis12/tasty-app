<?php

declare(strict_types=1);

namespace Tests\Feature\Risk;

use App\Application\Risk\Integrity\Cbor;
use App\Application\Risk\Integrity\Jwt;
use App\Domain\Accounts\Role;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RiskFlag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * App integrity (enterprise gaps B4): Play Integrity, App Attest and
 * DeviceCheck checked on the server, off until keys are set, and what a
 * failed or missing check does at checkout.
 *
 * Google and Apple are faked; App Attest is checked against a certificate
 * chain made here, with a test root in place of Apple's.
 */
final class AppIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const TEAM = 'TEAMID1234';

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['integrity.apple.team_id' => self::TEAM, 'integrity.apple.bundles.customer' => 'com.example.customer']);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function challenge(string $platform, string $install = 'phone-int-0001'): TestResponse
    {
        return $this->postJson('/api/v1/integrity/challenge', ['install_id' => $install, 'app' => 'customer', 'platform' => $platform]);
    }

    #[Test]
    public function with_no_keys_set_nothing_is_asked_of_the_apps(): void
    {
        $this->challenge('android')->assertOk()->assertJsonPath('data.wanted', false)->assertJsonPath('data.challenge', null);
        $this->challenge('ios')->assertOk()->assertJsonPath('data.wanted', false);

        $this->postJson('/api/v1/integrity/verify', [
            'install_id' => 'phone-int-0001', 'app' => 'customer', 'platform' => 'android',
            'method' => 'play_integrity', 'challenge' => 'x', 'token' => 'y',
        ])->assertOk()->assertJsonPath('data.passed', false)->assertJsonPath('data.reasons', ['not_configured']);

        $this->assertSame(0, DB::table('device_integrity_checks')->count());
    }

    // --- Play Integrity ---------------------------------------------------------

    private function configurePlay(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        config(['integrity.play.service_account' => json_encode([
            'client_email' => 'integrity@example.iam.gserviceaccount.com',
            'private_key' => $pem,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ])]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function fakeGoogle(string &$nonce, array $overrides = []): void
    {
        Http::fake(function (HttpRequest $request) use (&$nonce, $overrides) {
            if (str_contains($request->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'google-access', 'expires_in' => 3600]);
            }

            $this->assertSame('Bearer google-access', $request->header('Authorization')[0]);
            $this->assertStringContainsString('com.tastylife.customer:decodeIntegrityToken', $request->url());

            return Http::response(['tokenPayloadExternal' => array_replace_recursive([
                'requestDetails' => ['requestPackageName' => 'com.tastylife.customer', 'nonce' => $nonce, 'timestampMillis' => (string) (now()->getTimestamp() * 1000)],
                'appIntegrity' => ['appRecognitionVerdict' => 'PLAY_RECOGNIZED'],
                'deviceIntegrity' => ['deviceRecognitionVerdict' => ['MEETS_DEVICE_INTEGRITY']],
            ], $overrides)]);
        });
    }

    #[Test]
    public function a_play_integrity_token_is_decoded_by_google_and_kept_as_the_phone_s_verdict(): void
    {
        $this->configurePlay();
        $challenge = $this->challenge('android')->assertOk()->assertJsonPath('data.wanted', true)
            ->assertJsonPath('data.methods', ['play_integrity'])->json('data.challenge');
        $this->fakeGoogle($challenge);

        $verify = fn (string $c) => $this->postJson('/api/v1/integrity/verify', [
            'install_id' => 'phone-int-0001', 'app' => 'customer', 'platform' => 'android',
            'method' => 'play_integrity', 'challenge' => $c, 'token' => 'play-token',
        ]);

        $verify($challenge)->assertOk()->assertJsonPath('data.passed', true);
        $this->assertSame('passed', DB::table('device_integrity_checks')->sole()->verdict);

        // A challenge works once.
        $verify($challenge)->assertOk()->assertJsonPath('data.reasons', ['challenge_unknown']);
    }

    #[Test]
    public function a_rooted_phone_or_a_changed_app_fails(): void
    {
        $this->configurePlay();
        $challenge = $this->challenge('android')->json('data.challenge');
        $this->fakeGoogle($challenge, [
            'appIntegrity' => ['appRecognitionVerdict' => 'UNRECOGNIZED_VERSION'],
            'deviceIntegrity' => ['deviceRecognitionVerdict' => ['MEETS_BASIC_INTEGRITY']],
        ]);

        $this->postJson('/api/v1/integrity/verify', [
            'install_id' => 'phone-int-0001', 'app' => 'customer', 'platform' => 'android',
            'method' => 'play_integrity', 'challenge' => $challenge, 'token' => 'play-token',
        ])->assertOk()->assertJsonPath('data.passed', false)->assertJsonPath('data.reasons', ['app_not_recognized', 'device_integrity']);
    }

    #[Test]
    public function google_being_down_counts_as_no_check_rather_than_a_failed_one(): void
    {
        $this->configurePlay();
        Http::fake(['*' => Http::response('', 503)]);
        $challenge = $this->challenge('android')->json('data.challenge');

        $this->postJson('/api/v1/integrity/verify', [
            'install_id' => 'phone-int-0001', 'app' => 'customer', 'platform' => 'android',
            'method' => 'play_integrity', 'challenge' => $challenge, 'token' => 'play-token',
        ])->assertOk()->assertJsonPath('data.reasons', ['provider_unavailable']);

        $this->assertSame(0, DB::table('device_integrity_checks')->count());
    }

    // --- DeviceCheck ------------------------------------------------------------

    #[Test]
    public function a_device_check_token_is_confirmed_with_apple(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        config(['integrity.apple.device_check.key_id' => 'KEY123', 'integrity.apple.device_check.private_key' => $pem]);
        $public = openssl_pkey_get_details($key)['key'];

        Http::fake(function (HttpRequest $request) use ($public) {
            // The token Apple is sent is signed with our key (ES256).
            [$header, $claims, $signature] = explode('.', substr($request->header('Authorization')[0], 7));
            $raw = base64_decode(strtr($signature, '-_', '+/'));
            $this->assertSame(64, strlen($raw));
            $this->assertSame(['alg' => 'ES256', 'kid' => 'KEY123'], json_decode(base64_decode(strtr($header, '-_', '+/')), true));
            $this->assertSame(self::TEAM, json_decode(base64_decode(strtr($claims, '-_', '+/')), true)['iss']);
            $this->assertSame(1, openssl_verify("{$header}.{$claims}", self::rawToDer($raw), $public, OPENSSL_ALGO_SHA256));

            return $request['device_token'] === 'good' ? Http::response('', 200) : Http::response('Missing or badly formatted', 400);
        });

        foreach (['good' => true, 'bad' => false] as $token => $passes) {
            $challenge = $this->challenge('ios')->assertJsonPath('data.methods', ['device_check'])->json('data.challenge');
            $this->postJson('/api/v1/integrity/verify', [
                'install_id' => 'phone-int-0001', 'app' => 'customer', 'platform' => 'ios',
                'method' => 'device_check', 'challenge' => $challenge, 'token' => $token,
            ])->assertOk()->assertJsonPath('data.passed', $passes);
        }

        $this->assertSame(['passed', 'failed'], DB::table('device_integrity_checks')->orderBy('id')->pluck('verdict')->all());
    }

    // --- App Attest -------------------------------------------------------------

    #[Test]
    public function an_app_attest_key_is_registered_from_its_attestation_and_then_signs_each_check(): void
    {
        [$root, $intermediate, $intermediateKey] = $this->chain();
        config(['integrity.apple.app_attest.enabled' => true, 'integrity.apple.app_attest.environment' => 'development',
            'integrity.apple.app_attest.root_certificate' => $root]);

        $challenge = $this->challenge('ios')->assertJsonPath('data.methods', ['app_attest'])->json('data.challenge');
        $leafKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = openssl_pkey_get_details($leafKey);
        $keyBytes = hash('sha256', "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT), true);
        $keyId = base64_encode($keyBytes);
        $rpId = hash('sha256', self::TEAM.'.com.example.customer', true);
        $authData = $rpId."\x40".pack('N', 0).'appattestdevelop'.pack('n', 32).$keyBytes;
        $nonce = hash('sha256', $authData.hash('sha256', $challenge, true), true);
        $leaf = $this->leaf($leafKey, $intermediate, $intermediateKey, $nonce);

        $attestation = self::cbor(['fmt' => 'apple-appattest', 'attStmt' => ['x5c' => [self::der($leaf), self::der($intermediate)], 'receipt' => 'r'], 'authData' => $authData]);
        $attest = fn (string $c, string $object) => $this->postJson('/api/v1/integrity/attest', [
            'install_id' => 'phone-int-0001', 'app' => 'customer', 'key_id' => $keyId,
            'challenge' => $c, 'attestation' => base64_encode($object),
        ]);

        // Another challenge than the one in the certificate fails.
        $other = $this->challenge('ios')->json('data.challenge');
        $attest($other, $attestation)->assertOk()->assertJsonPath('data.reasons', ['nonce_mismatch']);

        $attest($challenge, $attestation)->assertOk()->assertJsonPath('data.passed', true);
        $this->assertSame('development', DB::table('app_attest_keys')->sole()->environment);

        // Each check: an assertion over a new challenge, its counter going up.
        $assert = function (int $counter, ?string $c = null) use ($keyId, $rpId, $leafKey): TestResponse {
            $c ??= $this->challenge('ios')->json('data.challenge');
            $data = $rpId."\x01".pack('N', $counter);
            openssl_sign(hash('sha256', $data.hash('sha256', $c, true), true), $signature, $leafKey, OPENSSL_ALGO_SHA256);

            return $this->postJson('/api/v1/integrity/verify', [
                'install_id' => 'phone-int-0001', 'app' => 'customer', 'platform' => 'ios', 'method' => 'app_attest',
                'challenge' => $c, 'key_id' => $keyId, 'assertion' => base64_encode(self::cbor(['signature' => $signature, 'authenticatorData' => $data])),
            ]);
        };

        $assert(1)->assertOk()->assertJsonPath('data.passed', true);
        $assert(1)->assertOk()->assertJsonPath('data.reasons', ['counter']);
        $assert(2)->assertOk()->assertJsonPath('data.passed', true);

        // The key belongs to its own phone.
        $c = $this->challenge('ios', 'another-phone-02')->json('data.challenge');
        $this->postJson('/api/v1/integrity/verify', [
            'install_id' => 'another-phone-02', 'app' => 'customer', 'platform' => 'ios', 'method' => 'app_attest',
            'challenge' => $c, 'key_id' => $keyId, 'assertion' => base64_encode('x'),
        ])->assertOk()->assertJsonPath('data.reasons', ['unknown_key']);
    }

    #[Test]
    public function an_attestation_from_another_chain_is_refused(): void
    {
        [$root] = $this->chain();
        [, $strangerIntermediate, $strangerKey] = $this->chain();
        config(['integrity.apple.app_attest.enabled' => true, 'integrity.apple.app_attest.root_certificate' => $root]);

        $challenge = $this->challenge('ios')->json('data.challenge');
        $leafKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $leaf = $this->leaf($leafKey, $strangerIntermediate, $strangerKey, random_bytes(32));

        $this->postJson('/api/v1/integrity/attest', [
            'install_id' => 'phone-int-0001', 'app' => 'customer', 'key_id' => base64_encode(random_bytes(32)), 'challenge' => $challenge,
            'attestation' => base64_encode(self::cbor(['fmt' => 'apple-appattest', 'attStmt' => ['x5c' => [self::der($leaf), self::der($strangerIntermediate)]], 'authData' => str_repeat("\0", 90)])),
        ])->assertOk()->assertJsonPath('data.reasons', ['certificate_chain']);
    }

    // --- At checkout --------------------------------------------------------------

    private function checkout(string $install, string $platform): TestResponse
    {
        $restaurant = Restaurant::factory()->create();
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $branch->id]);
        }
        $item = MenuItem::factory()->create(['menu_category_id' => MenuCategory::factory()->create(['restaurant_id' => $restaurant->id])->id, 'price_centimes' => 850000]);
        $login = User::factory()->withRole(Role::Customer)->create();
        $customer = Customer::factory()->create(['user_id' => $login->id]);
        $address = CustomerAddress::factory()->at(-4.3167, 15.3000)->create(['customer_id' => $customer->id]);
        $lines = [['item_id' => $item->public_id, 'quantity' => 1]];

        $quote = $this->actingAs($login)->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $branch->public_id, 'address_id' => $address->public_id, 'lines' => $lines,
        ])->json('data');

        return $this->actingAs($login)
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'X-Install-Id' => $install, 'X-Platform' => $platform])
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $branch->public_id, 'address_id' => $address->public_id, 'lines' => $lines,
                'quote_id' => $quote['quote']['id'], 'client_total_centimes' => $quote['total_centimes'],
                'client_payable_centimes' => $quote['payable_total_centimes'],
            ]);
    }

    #[Test]
    public function a_phone_that_failed_its_check_has_its_order_held_for_review(): void
    {
        $this->configurePlay();
        DB::table('device_integrity_checks')->insert([
            'install_id' => 'rooted-phone-01', 'app' => 'customer', 'platform' => 'android', 'method' => 'play_integrity',
            'verdict' => 'failed', 'reasons' => json_encode(['device_integrity']), 'checked_at' => now(),
        ]);

        $this->checkout('rooted-phone-01', 'android')->assertCreated();

        $this->assertTrue(Order::query()->sole()->isOnRiskHold());
        $flag = RiskFlag::query()->sole();
        $this->assertSame('app_integrity', $flag->rule);
        $this->assertSame(['device_integrity'], $flag->details['rules'][0]['reasons']);
    }

    #[Test]
    public function no_check_at_all_follows_the_missing_rule_and_an_unconfigured_platform_is_left_alone(): void
    {
        $this->configurePlay();
        config(['risk.app_integrity.missing_action' => 'block']);

        // An iPhone: no Apple keys, so not checked.
        $this->checkout('iphone-0000001', 'ios')->assertCreated();

        // An Android phone that never sent a check.
        $this->checkout('android-000001', 'android')->assertStatus(403)->assertJsonPath('error.code', 'RISK_BLOCKED');
        $this->assertSame('app_integrity.missing', DB::table('risk_decisions')->value('rule'));
    }

    #[Test]
    public function cbor_and_signature_helpers_refuse_what_they_cannot_read(): void
    {
        $this->assertSame(['a' => [1, -2, 'x'], 'b' => true], Cbor::decode(self::cbor(['a' => [1, -2, 'x'], 'b' => true])));

        foreach (["\x5f", "\x42a", "\xa1\x01"] as $broken) {
            try {
                Cbor::decode($broken);
                $this->fail('Should be refused: '.bin2hex($broken));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(64, strlen(Jwt::derToRaw("\x30\x45\x02\x21\x00".str_repeat("\x81", 32)."\x02\x20".str_repeat("\x11", 32), 32)));
    }

    // --- Helpers ----------------------------------------------------------------

    /** @return array{0: string, 1: string, 2: \OpenSSLAsymmetricKey} root file, intermediate PEM, intermediate key */
    private function chain(): array
    {
        $config = $this->opensslConfig('');
        $rootKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
        $root = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test App Attestation Root'], $rootKey, ['config' => $config, 'digest_alg' => 'sha384']),
            null, $rootKey, 30, ['config' => $config, 'digest_alg' => 'sha384', 'x509_extensions' => 'ca_ext'], 1);
        openssl_x509_export($root, $rootPem);

        $intermediateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
        $intermediate = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test App Attestation CA 1'], $intermediateKey, ['config' => $config, 'digest_alg' => 'sha384']),
            $root, $rootKey, 30, ['config' => $config, 'digest_alg' => 'sha384', 'x509_extensions' => 'ca_ext'], 2);
        openssl_x509_export($intermediate, $intermediatePem);

        $file = tempnam(sys_get_temp_dir(), 'attest-root-');
        file_put_contents($file, $rootPem);
        $this->files[] = $file;

        return [$file, $intermediatePem, $intermediateKey];
    }

    private function leaf(\OpenSSLAsymmetricKey $key, string $intermediatePem, \OpenSSLAsymmetricKey $intermediateKey, string $nonce): string
    {
        $hex = implode(':', str_split(strtoupper(bin2hex($nonce)), 2));
        $config = $this->opensslConfig("[ leaf_ext ]\nbasicConstraints = CA:FALSE\n1.2.840.113635.100.8.2 = DER:30:24:A1:22:04:20:{$hex}\n");
        $leaf = openssl_csr_sign(openssl_csr_new(['commonName' => 'credential'], $key, ['config' => $config, 'digest_alg' => 'sha256']),
            $intermediatePem, $intermediateKey, 1, ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'leaf_ext'], 3);
        openssl_x509_export($leaf, $pem);

        return $pem;
    }

    private function opensslConfig(string $extra): string
    {
        $file = tempnam(sys_get_temp_dir(), 'openssl-');
        file_put_contents($file, "[ req ]\ndistinguished_name = dn\n[ dn ]\n[ ca_ext ]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, keyCertSign, cRLSign\n{$extra}");
        $this->files[] = $file;

        return $file;
    }

    private static function der(string $pem): string
    {
        return base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $pem));
    }

    private static function rawToDer(string $raw): string
    {
        $int = function (string $part): string {
            $part = ltrim($part, "\0");
            if ($part === '' || ord($part[0]) & 0x80) {
                $part = "\0".$part;
            }

            return "\x02".chr(strlen($part)).$part;
        };
        $body = $int(substr($raw, 0, 32)).$int(substr($raw, 32));

        return "\x30".chr(strlen($body)).$body;
    }

    /** A small CBOR writer for the test: maps with string keys, lists, strings, small ints, booleans. */
    private static function cbor(mixed $value): string
    {
        $head = function (int $major, int $length): string {
            return match (true) {
                $length < 24 => chr(($major << 5) | $length),
                $length < 256 => chr(($major << 5) | 24).chr($length),
                $length < 65536 => chr(($major << 5) | 25).pack('n', $length),
                default => chr(($major << 5) | 26).pack('N', $length),
            };
        };

        return match (true) {
            is_bool($value) => $value ? "\xf5" : "\xf4",
            is_int($value) => $value >= 0 ? $head(0, $value) : $head(1, -1 - $value),
            // Text when it reads as text, otherwise bytes.
            is_string($value) => (mb_check_encoding($value, 'UTF-8') && ctype_print($value) ? $head(3, strlen($value)) : $head(2, strlen($value))).$value,
            is_array($value) && array_is_list($value) => $head(4, count($value)).implode('', array_map(fn ($v) => self::cbor($v), $value)),
            is_array($value) => $head(5, count($value)).implode('', array_map(fn ($k, $v) => self::cbor((string) $k).self::cbor($v), array_keys($value), $value)),
        };
    }
}
