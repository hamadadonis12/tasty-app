<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\Accounts\Role;
use App\Models\AuditLog;
use App\Models\DeviceToken;
use App\Models\User;
use App\Support\Security\KnownSignIns;
use App\Support\Security\Recognition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        RateLimiter::clear('login');
    }

    #[Test]
    public function a_driver_signs_in_by_phone_and_receives_a_token(): void
    {
        $user = User::factory()->driver()->create(['phone' => '+243900000001']);

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243900000001',
            'password' => 'password',
            'device_name' => 'pixel-7',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.user.role', Role::Driver->value)
            ->assertJsonStructure(['data' => ['user' => ['id', 'name', 'role', 'permissions'], 'token'], 'meta' => ['request_id']]);

        $this->assertNotEmpty($response->json('data.token'));

        // The external identifier is the uuid, never the row id.
        $this->assertSame($user->public_id, $response->json('data.user.id'));
        $this->assertNotSame((string) $user->id, $response->json('data.user.id'));
    }

    #[Test]
    public function a_browser_cannot_sign_in_to_a_cookie_session(): void
    {
        // Review M2: a cookie session outlived "sign out everywhere", which
        // deletes tokens only. No client used it; it is gone.
        User::factory()->owner()->create(['email' => 'owner@burgerlab.test']);

        $this->withHeaders($this->portalHeaders())
            ->postJson('/api/v1/auth/login', [
                'identifier' => 'owner@burgerlab.test',
                'password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('device_name', 'error.details');

        $this->assertGuest('web');
    }

    #[Test]
    public function a_portal_sign_in_gets_a_token_and_no_session_cookie(): void
    {
        User::factory()->owner()->create(['email' => 'owner@burgerlab.test']);

        $response = $this->withHeaders($this->portalHeaders())
            ->postJson('/api/v1/auth/login', [
                'identifier' => 'owner@burgerlab.test',
                'password' => 'password',
                'device_name' => 'owner-portal:abc',
            ]);

        $response->assertOk()->assertJsonPath('data.user.role', Role::RestaurantOwner->value);
        $this->assertNotEmpty($response->json('data.token'));
        $response->assertCookieMissing((string) config('session.cookie'));
        $this->assertGuest('web');
    }

    #[Test]
    public function a_wrong_password_and_an_unknown_account_are_indistinguishable(): void
    {
        User::factory()->driver()->create(['phone' => '+243900000002']);

        $wrongPassword = $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243900000002', 'password' => 'not-the-password', 'device_name' => 'x',
        ]);

        $unknownAccount = $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243999999999', 'password' => 'not-the-password', 'device_name' => 'x',
        ]);

        // Identical status and body, so the endpoint cannot be used to find out
        // which phone numbers have accounts.
        $wrongPassword->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $unknownAccount->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->assertSame($wrongPassword->json('error.message'), $unknownAccount->json('error.message'));
    }

    #[Test]
    public function a_suspended_account_cannot_sign_in(): void
    {
        User::factory()->driver()->suspended('Failed KYC review')->create(['phone' => '+243900000003']);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243900000003', 'password' => 'password', 'device_name' => 'x',
        ])->assertStatus(401)->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
    }

    #[Test]
    public function suspension_revokes_a_token_that_is_already_in_use(): void
    {
        $user = User::factory()->driver()->create();
        $token = $user->createToken('pixel-7')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        // Suspended mid-shift. The credential in the driver's hand must stop
        // working on the next request, not at the end of the day.
        $user->suspend('Suspended during an active session');
        $this->forgetAuthenticatedUser();

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    #[Test]
    public function logging_out_invalidates_the_token(): void
    {
        $user = User::factory()->driver()->create();
        $token = $user->createToken('pixel-7')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->forgetAuthenticatedUser();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->assertSame(0, $user->tokens()->count());
    }

    #[Test]
    public function an_unauthenticated_request_is_refused_in_the_standard_envelope(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonStructure(['error' => ['code', 'message', 'details', 'request_id']]);
    }

    #[Test]
    public function login_is_rate_limited(): void
    {
        User::factory()->driver()->create(['phone' => '+243900000004']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => '+243900000004', 'password' => 'wrong', 'device_name' => 'x',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243900000004', 'password' => 'wrong', 'device_name' => 'x',
        ])->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');
    }

    #[Test]
    public function writing_a_phone_number_differently_does_not_reset_the_login_limit(): void
    {
        // Audit M1: each spelling used to get its own counter.
        User::factory()->driver()->create(['phone' => '+243891234567']);

        foreach (['0891234567', '089 123 4567', '+243-891234567', '00243891234567', '0891234567a'] as $spelling) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => $spelling, 'password' => 'wrong', 'device_name' => 'x',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '0x8x9x1x2x3x4x5x6x7', 'password' => 'wrong', 'device_name' => 'x',
        ])->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');
    }

    #[Test]
    public function an_email_in_capitals_shares_the_lower_case_limit(): void
    {
        User::factory()->owner()->create(['email' => 'limit@burgerlab.test']);

        foreach (['limit@burgerlab.test', 'LIMIT@burgerlab.test', ' Limit@BurgerLab.test ', 'limit@BURGERLAB.test', 'liMit@burgerlab.test'] as $spelling) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => $spelling, 'password' => 'wrong', 'device_name' => 'x',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'LiMiT@burgerlab.test', 'password' => 'wrong', 'device_name' => 'x',
        ])->assertStatus(429);
    }

    #[Test]
    public function guessing_from_many_networks_slows_down_but_never_locks_the_owner_out(): void
    {
        // Review L3: 50 wrong passwords an hour, from anyone, locked the
        // account for its owner too.
        User::factory()->driver()->create(['phone' => '+243891234567']);
        $try = fn (string $ip, string $password) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', ['identifier' => '0891234567', 'password' => $password, 'device_name' => 'x']);

        // The owner signed in from home last week.
        $try('198.51.100.7', 'password')->assertOk();

        // Every try from an address not yet known counts, the owner's first
        // sign-in included: 19 more fill the free allowance of 20.
        foreach (range(1, 19) as $n) {
            $try("10.0.{$n}.1", 'guess')->assertStatus(401);
        }

        // Past the free allowance one more try gets the next slot; a second
        // one at the same moment must wait, briefly.
        $try('10.0.98.1', 'guess')->assertStatus(401);
        $wait = $try('10.0.99.1', 'guess')->assertStatus(429)->json('error.details.retry_after_seconds');
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(60, $wait);

        // The owner on their usual network is not held up at all...
        $this->forgetAuthenticatedUser();
        $try('198.51.100.7', 'password')->assertOk();

        // ...and even on a new network waits at most a minute.
        $this->travel(61)->seconds();
        $this->forgetAuthenticatedUser();
        $try('192.0.2.50', 'password')->assertOk();
    }

    #[Test]
    public function strangers_get_at_most_fifty_checked_tries_an_hour_at_one_account(): void
    {
        // PR #53 review, finding 1: the hard per-account ceiling is back for
        // addresses the account has never signed in from. PR #60 review,
        // finding 1: only tries actually let through count towards it.
        User::factory()->driver()->create(['phone' => '+243891234567']);
        $try = fn (string $ip, string $password) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', ['identifier' => '0891234567', 'password' => $password, 'device_name' => 'x']);

        // The owner, at home: their first sign-in there is one of the 50.
        $try('198.51.100.7', 'password')->assertOk();

        foreach (range(1, 49) as $n) {
            $this->travel(61)->seconds(); // past any progressive wait
            $try("10.{$n}.0.1", 'guess')->assertStatus(401);
        }

        $this->travel(61)->seconds();
        $try('10.200.0.1', 'guess')->assertStatus(429);
        // Even the right password from a stranger's address waits for the hour.
        $try('10.201.0.1', 'password')->assertStatus(429);

        // The owner at home is not affected.
        $this->forgetAuthenticatedUser();
        $try('198.51.100.7', 'password')->assertOk();
    }

    #[Test]
    public function tries_the_delay_turned_away_do_not_use_up_the_ceiling(): void
    {
        // PR #60 review, finding 1: eleven addresses on two networks spent the
        // hour's 50 in a minute - most of them tries the delay had already
        // refused - and the owner was then refused from any new address for
        // the hour, even with the right password.
        User::factory()->owner()->create(['email' => 'owner@burgerlab.test']);
        $try = fn (string $ip, string $password) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', ['identifier' => 'owner@burgerlab.test', 'password' => $password, 'device_name' => 'owner-portal:x']);

        $statuses = [];
        foreach (['10.1.1', '10.1.2'] as $network) {
            foreach (range(1, 6) as $host) {
                foreach (range(1, 5) as $_) {
                    $statuses[] = $try("{$network}.{$host}", 'guess')->status();
                }
            }
        }

        // 20 free, one more on the next slot; the rest were told to wait.
        $this->assertSame(21, count(array_keys($statuses, 401, true)), json_encode(array_count_values($statuses)));

        // A minute later the owner, on an address nobody has used, gets in.
        $this->travel(61)->seconds();
        $try('192.0.2.50', 'password')->assertOk();
    }

    #[Test]
    public function a_stranger_on_the_same_network_cannot_lock_out_the_persons_own_phone(): void
    {
        // Tracker NF-150: the per-network limit (30 an hour per account and
        // /24) applied to everyone. Under carrier NAT a stranger shares the
        // driver's network, spent it, and the driver could not sign in.
        User::factory()->driver()->create(['phone' => '+243891234567']);
        $phone = ['install_id' => 'driver-phone-0001', 'platform' => 'android'];
        $try = fn (string $ip, string $password, ?array $device = null) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', array_filter(['identifier' => '0891234567', 'password' => $password, 'device_name' => 'driver-app', 'device' => $device]));

        // The driver signed in on their phone last week.
        $try('41.243.7.10', 'password', $phone)->assertOk();
        $this->forgetAuthenticatedUser();

        // A stranger on the same carrier network spends the rest of its 30
        // tries (the driver's own sign-in there was the first), claiming an
        // install id of their own.
        foreach (range(1, 29) as $n) {
            $try('41.243.7.'.(100 + intdiv($n, 5)), 'guess', ['install_id' => 'made-up-install', 'platform' => 'android'])->assertStatus(401);
        }
        $try('41.243.7.120', 'guess')->assertStatus(429);
        $try('41.243.7.121', 'password')->assertStatus(429);

        // The driver's phone, on a new address of that network, still gets in.
        $try('41.243.7.55', 'password', $phone)->assertOk();
        $this->forgetAuthenticatedUser();

        // So does the exact address they used before: its tries are its own.
        $try('41.243.7.10', 'password')->assertOk();
    }

    #[Test]
    public function a_known_phone_is_held_only_to_the_per_address_limit(): void
    {
        User::factory()->driver()->create(['phone' => '+243891234567']);
        $phone = ['install_id' => 'driver-phone-0001', 'platform' => 'android'];
        $try = fn (string $ip, string $password) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', ['identifier' => '0891234567', 'password' => $password, 'device_name' => 'driver-app', 'device' => $phone]);

        $try('41.243.7.10', 'password')->assertOk();
        $this->forgetAuthenticatedUser();

        // Its owner mistyping on a new network is never made to wait...
        foreach (range(1, 4) as $_) {
            $try('102.68.1.1', 'typo')->assertStatus(401);
        }
        $try('102.68.1.1', 'password')->assertOk();

        // ...but the route's five a minute per account and address still hold.
        $this->forgetAuthenticatedUser();
        $try('102.68.1.1', 'typo')->assertStatus(429);
    }

    #[Test]
    public function a_portal_browser_is_recognised_but_not_recorded_as_a_phone(): void
    {
        $user = User::factory()->driver()->create(['phone' => '+243891234567']);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '0891234567', 'password' => 'password', 'device_name' => 'owner-portal:x',
            'device' => ['install_id' => 'browser-0123456789', 'platform' => 'web'],
        ])->assertOk();

        $this->assertSame(0, DeviceToken::where('user_id', $user->id)->count());
        $this->assertSame(
            Recognition::Device,
            KnownSignIns::recognise('user:'.$user->id, '203.0.113.200', 'browser-0123456789'),
        );
    }

    #[Test]
    public function signing_in_and_out_is_audited(): void
    {
        $user = User::factory()->driver()->create(['phone' => '+243900000005']);

        $token = $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243900000005', 'password' => 'password', 'device_name' => 'pixel-7',
        ])->json('data.token');

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertSame(1, AuditLog::where('action', 'auth.login')->where('actor_id', $user->id)->count());
        $this->assertSame(1, AuditLog::where('action', 'auth.logout')->where('actor_id', $user->id)->count());
    }

    #[Test]
    public function the_audit_trail_cannot_be_rewritten(): void
    {
        $user = User::factory()->admin()->create();
        $log = AuditLog::create(['actor_id' => $user->id, 'action' => 'test.action']);

        $this->expectException(\LogicException::class);
        $log->update(['action' => 'something.else']);
    }

    #[Test]
    public function validation_failures_use_the_standard_envelope(): void
    {
        $this->postJson('/api/v1/auth/login', ['identifier' => ''])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['identifier', 'password']]]);
    }

    #[Test]
    public function an_unauthenticated_request_is_a_401_even_without_an_accept_header(): void
    {
        /*
         * Laravel's default sends a guest to the `login` route, which an
         * API-only application does not have - so the request died with
         * RouteNotFoundException and left as a 500 saying "Something went
         * wrong" instead of a 401 saying "sign in".
         *
         * It only showed when the caller omitted `Accept: application/json`,
         * which is exactly what a browser address bar, a webhook and a
         * misconfigured client all do.
         */
        $response = $this->call('GET', '/api/v1/customer/me');

        $response->assertStatus(401);
        $this->assertSame('UNAUTHENTICATED', $response->json('error.code'));
    }

    #[Test]
    public function every_protected_surface_refuses_a_guest_the_same_way(): void
    {
        $this->seedRoles();

        foreach ([
            '/api/v1/customer/me',
            '/api/v1/driver/profile',
            '/api/v1/owner/restaurants',
            '/api/v1/admin/dashboard',
        ] as $path) {
            $response = $this->call('GET', $path);

            $this->assertSame(401, $response->getStatusCode(), $path);
            $this->assertSame('UNAUTHENTICATED', $response->json('error.code'), $path);
        }
    }

    #[Test]
    public function a_wrong_password_on_a_real_account_is_recorded_without_the_password(): void
    {
        $user = User::factory()->owner()->create(['email' => 'owner@burgerlab.test']);

        $this->postJson('/api/v1/auth/login', ['identifier' => 'owner@burgerlab.test', 'password' => 'not-it-123', 'device_name' => 'x'])
            ->assertStatus(401);

        $log = AuditLog::where('action', 'auth.login.failed')->sole();
        $this->assertSame($user->id, $log->actor_id);
        $this->assertStringNotContainsString('not-it-123', json_encode($log->toArray()));
    }

    #[Test]
    public function sending_the_identifier_as_a_list_is_a_validation_error_not_a_crash(): void
    {
        $this->postJson('/api/v1/auth/login', ['identifier' => ['a', 'b'], 'password' => 'x'])
            ->assertStatus(422);
    }

    #[Test]
    public function signing_in_on_a_second_browser_does_not_end_the_first(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'two-browsers@burgerlab.test']);
        $sign = fn (string $device) => $this->postJson('/api/v1/auth/login', [
            'identifier' => 'two-browsers@burgerlab.test', 'password' => 'password', 'device_name' => $device,
        ])->assertOk()->json('data.token');

        // Audits OP-03 / AP-04: the portals now name each sign-in.
        $first = $sign('owner-portal:aaaa');
        $this->travel(61)->seconds();
        $second = $sign('owner-portal:bbbb');

        $this->assertNotSame($first, $second);
        $this->assertSame(2, $owner->tokens()->count());

        // Sign-ins cannot pile up working credentials: the newest ten stay.
        foreach (range(1, 12) as $n) {
            $this->travel(61)->seconds(); // past the per-minute sign-in limit
            $sign("owner-portal:{$n}");
        }

        $this->assertSame(10, $owner->tokens()->count());
        $this->assertSame(0, $owner->tokens()->where('name', 'owner-portal:aaaa')->count());
    }

    #[Test]
    public function portal_tokens_expire_with_the_portal_session(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'lifetime@burgerlab.test']);
        $sign = fn (string $device) => $this->postJson('/api/v1/auth/login', [
            'identifier' => 'lifetime@burgerlab.test', 'password' => 'password', 'device_name' => $device,
        ])->assertOk();

        // Audits AP-14 / OP-09: a copied portal cookie stops working when the
        // portal's own session would have ended.
        $plain = $sign('owner-portal:abc')->json('data.token');
        $token = $owner->tokens()->sole();
        $this->assertEqualsWithDelta(now()->addHours(12)->getTimestamp(), $token->expires_at->getTimestamp(), 5);

        $this->travel(13)->hours();
        $this->forgetAuthenticatedUser();
        $this->withToken($plain)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    #[Test]
    public function the_role_not_the_device_name_decides_how_long_a_token_lives(): void
    {
        // Review L1: any device name but the portals' used to get 30 days.
        $admin = User::factory()->admin()->create(['email' => 'ops@tastylife.test']);
        $owner = User::factory()->owner()->create(['email' => 'boss@burgerlab.test']);
        $driver = User::factory()->driver()->create(['phone' => '+243891234500']);

        foreach (['ops@tastylife.test', 'boss@burgerlab.test', '+243891234500'] as $identifier) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => $identifier, 'password' => 'password', 'device_name' => 'x',
            ])->assertOk();
        }

        $this->assertEqualsWithDelta(now()->addHours(4)->getTimestamp(), $admin->tokens()->sole()->expires_at->getTimestamp(), 5);
        $this->assertEqualsWithDelta(now()->addHours(12)->getTimestamp(), $owner->tokens()->sole()->expires_at->getTimestamp(), 5);
        // The driver app keeps the long-lived default.
        $this->assertNull($driver->tokens()->sole()->expires_at);
    }

    #[Test]
    public function a_driver_can_sign_in_with_the_number_as_people_write_it(): void
    {
        User::factory()->driver()->create(['phone' => '+243891234567']);

        // Audit DA-15.
        $this->postJson('/api/v1/auth/login', [
            'identifier' => '089 123 4567', 'password' => 'password', 'device_name' => 'pixel',
        ])->assertOk()->assertJsonStructure(['data' => ['token']]);
    }
}
