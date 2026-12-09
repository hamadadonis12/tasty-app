<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CustomerAuthService;
use App\Application\Customers\OtpService;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The gaps between the limits.
 *
 * Each limit here existed and each could be walked around: a lockout that the
 * next request undid, a per-number limit that counted "+243 85..." and
 * "085..." as different people, no ceiling on a day's sending, tokens that
 * lived forever, and a customer signup that crashed for anyone who already
 * drove or cooked for TastyLife.
 */
final class AuthAbuseLimitsTest extends TestCase
{
    use RefreshDatabase;

    private OtpService $otp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);
        $this->otp = app(OtpService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lockOut(PhoneNumber $phone): void
    {
        $this->otp->issue($phone, OtpPurpose::Login);

        for ($i = 0; $i < (int) config('otp.max_attempts'); $i++) {
            try {
                $this->otp->verify($phone, OtpPurpose::Login, '000000x');
            } catch (DomainException) {
                // Expected: every guess is wrong.
            }
        }
    }

    // --- Row 13 --------------------------------------------------------------

    #[Test]
    public function a_locked_number_cannot_ask_for_a_fresh_code_straight_away(): void
    {
        $phone = PhoneNumber::parse('+243850000001');
        $this->lockOut($phone);

        $this->assertNotNull(OtpCode::latest('id')->first()->locked_at);

        try {
            $this->otp->issue($phone, OtpPurpose::Login);
            $this->fail('A locked number was issued a new code at once.');
        } catch (DomainException $e) {
            $this->assertSame('RATE_LIMITED', $e->errorCode->value);
            $this->assertGreaterThan(60, $e->details['retry_after_seconds']);
        }
    }

    #[Test]
    public function the_lock_lifts_after_the_lockout_period(): void
    {
        $phone = PhoneNumber::parse('+243850000001');
        $this->lockOut($phone);

        Carbon::setTestNow(now()->addMinutes((int) config('otp.lockout_minutes') + 1));

        $result = $this->otp->issue($phone, OtpPurpose::Login);

        $this->assertNotNull($result['code']);
    }

    // --- Row 11 --------------------------------------------------------------

    #[Test]
    public function writing_a_number_differently_does_not_buy_more_requests(): void
    {
        $forms = ['+243850000001', '0850000001', '+243 850 000 001', '243850000001'];

        $statuses = [];
        foreach ($forms as $phone) {
            $statuses[] = $this->postJson('/api/v1/customer/auth/login/request', ['phone' => $phone])->status();
        }

        // Three a minute per number, however it is written. The first may be
        // refused by the cooldown rather than the limiter, but the fourth must
        // be refused by the limiter.
        $this->assertSame(429, $statuses[3], 'The fourth spelling of one number got through: '.json_encode($statuses));
    }

    // --- Row 12 --------------------------------------------------------------

    #[Test]
    public function a_number_has_a_daily_ceiling(): void
    {
        config(['otp.daily_per_phone' => 2]);

        $codes = [];
        for ($i = 0; $i < 3; $i++) {
            // Far enough apart that neither the cooldown nor the per-minute
            // limit is what refuses the third.
            Carbon::setTestNow(now()->addMinutes(5));
            $codes[] = $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '+243850000001'])->status();
        }

        $this->assertSame(429, $codes[2], json_encode($codes));
    }

    #[Test]
    public function someone_else_using_up_a_number_does_not_lock_its_owner_out(): void
    {
        // Audit NF-001: the allowance was the number's alone, so anyone could
        // spend it and the real person got no code all day.
        config(['otp.daily_per_phone' => 2]);

        foreach (range(1, 3) as $_) {
            Carbon::setTestNow(now()->addMinutes(5));
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
                ->postJson('/api/v1/customer/auth/login/request', ['phone' => '+243850000001']);
        }

        Carbon::setTestNow(now()->addMinutes(5));
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->postJson('/api/v1/customer/auth/login/request', ['phone' => '+243850000001'])
            ->assertOk();
    }

    #[Test]
    public function past_its_daily_allowance_a_number_is_slowed_down_not_stopped(): void
    {
        // Review L3: a hard ceiling of 30 a day let anyone spend the owner's
        // codes for the day. Past the allowance the codes are spaced out.
        config(['otp.daily_per_phone' => 10, 'otp.daily_per_phone_all_addresses' => 2,
            'otp.over_allowance_base_seconds' => 120, 'otp.over_allowance_max_seconds' => 900]);

        $request = function (string $ip, int $minutesLater): int {
            Carbon::setTestNow(now()->addMinutes($minutesLater));

            return $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/v1/customer/auth/login/request', ['phone' => '+243850000001'])->status();
        };

        $this->assertSame(200, $request('203.0.113.1', 5));
        $this->assertSame(200, $request('203.0.113.2', 5));
        // Third: two minutes after the second is enough.
        $this->assertSame(200, $request('203.0.113.3', 3));
        // Fourth: now four minutes are needed, three is too soon...
        $this->assertSame(429, $request('203.0.113.4', 3));
        // ...and it goes through once they have passed.
        $this->assertSame(200, $request('203.0.113.5', 2));
    }

    #[Test]
    public function the_slow_down_never_waits_longer_than_the_maximum(): void
    {
        config(['otp.daily_per_phone_all_addresses' => 1, 'otp.over_allowance_base_seconds' => 120, 'otp.over_allowance_max_seconds' => 900]);
        $phone = PhoneNumber::parse('+243850000001');

        foreach (range(1, 8) as $n) {
            Carbon::setTestNow(now()->addSeconds(901));
            $this->otp->issue($phone, OtpPurpose::Login, ip: "203.0.113.{$n}");
        }

        try {
            $this->otp->issue($phone, OtpPurpose::Login, ip: '203.0.113.99');
            $this->fail('Asking again at once should have to wait.');
        } catch (DomainException $e) {
            $this->assertLessThanOrEqual(900, $e->details['retry_after_seconds']);
        }
    }

    #[Test]
    public function an_address_that_signed_in_with_the_number_is_not_slowed_down(): void
    {
        config(['otp.daily_per_phone_all_addresses' => 1, 'otp.over_allowance_base_seconds' => 600]);
        $phone = PhoneNumber::parse('+243850000001');

        // The owner signed in from home before.
        $code = $this->otp->issue($phone, OtpPurpose::Login, ip: '198.51.100.7')['code'];
        $this->otp->verify($phone, OtpPurpose::Login, $code, ip: '198.51.100.7');

        // A stranger uses the allowance up.
        Carbon::setTestNow(now()->addMinutes(2));
        try {
            $this->otp->issue($phone, OtpPurpose::Login, ip: '203.0.113.9');
        } catch (DomainException) {
            // Already over the allowance of one: refused, as expected.
        }

        Carbon::setTestNow(now()->addMinutes(2));
        $this->assertNotNull($this->otp->issue($phone, OtpPurpose::Login, ip: '198.51.100.7')['code']);
    }

    #[Test]
    public function a_stranger_sending_wrong_codes_does_not_lock_the_owner_out(): void
    {
        // Review L3: five wrong codes locked the number for everyone.
        $phone = PhoneNumber::parse('+243850000001');
        $this->otp->issue($phone, OtpPurpose::Login, ip: '203.0.113.9');

        for ($i = 0; $i < (int) config('otp.max_attempts'); $i++) {
            try {
                $this->otp->verify($phone, OtpPurpose::Login, '000000x', ip: '203.0.113.9');
            } catch (DomainException) {
                // Every guess is wrong.
            }
        }

        // The owner, on their own network, gets a code and signs in.
        $code = $this->otp->issue($phone, OtpPurpose::Login, ip: '198.51.100.7')['code'];
        $this->assertSame((int) OtpCode::latest('id')->value('id'), $this->otp->verify($phone, OtpPurpose::Login, $code, ip: '198.51.100.7')->id);
    }

    #[Test]
    public function the_address_that_guessed_stays_locked_out_of_the_next_code_too(): void
    {
        $phone = PhoneNumber::parse('+243850000001');
        $this->otp->issue($phone, OtpPurpose::Login, ip: '203.0.113.9');

        for ($i = 0; $i < (int) config('otp.max_attempts'); $i++) {
            try {
                $this->otp->verify($phone, OtpPurpose::Login, '000000x', ip: '203.0.113.9');
            } catch (DomainException) {
                // Every guess is wrong.
            }
        }

        $this->otp->issue($phone, OtpPurpose::Login, ip: '198.51.100.7');
        $before = (int) OtpCode::latest('id')->value('attempts');

        try {
            $this->otp->verify($phone, OtpPurpose::Login, '123456', ip: '203.0.113.9');
            $this->fail('A locked address guessed at the owner\'s new code.');
        } catch (DomainException $e) {
            $this->assertSame('RATE_LIMITED', $e->errorCode->value);
        }

        // Its guess was not even counted against the owner's code.
        $this->assertSame($before, (int) OtpCode::latest('id')->value('attempts'));
    }

    // --- Row 15 and row 32 ---------------------------------------------------

    #[Test]
    public function a_driver_can_sign_up_as_a_customer_with_their_own_number(): void
    {
        $driver = Driver::factory()->create();
        $driverUser = $driver->user;
        $driverUser->forceFill(['phone' => '+243850000077'])->save();

        $auth = app(CustomerAuthService::class);

        $started = $auth->beginSignup([
            'first_name' => 'Patrick', 'last_name' => 'Mulumba',
            'email' => $driverUser->email, 'phone' => '+243850000077',
        ]);

        $result = $auth->verifySignup('+243850000077', $started['code'], 'phone', $started['registration_id']);

        $this->assertNotEmpty($result['token']);

        $customerUser = $result['customer']->user;

        // Two accounts, not one: the customer code flow must never hand out a
        // token for the driver account.
        $this->assertNotSame($driverUser->id, $customerUser->id);
        $this->assertTrue($driverUser->fresh()->hasRole('driver'));
        $this->assertFalse($driverUser->fresh()->hasRole('customer'));

        // And it did not take the driver's phone or email on the shared table.
        $this->assertNull($customerUser->phone);
        $this->assertNotSame(mb_strtolower($driverUser->email), mb_strtolower($customerUser->email));

        // The customer still signs in by that number.
        $this->assertSame('+243850000077', $result['customer']->phone);
    }

    #[Test]
    public function a_customer_email_is_not_recorded_as_verified(): void
    {
        $auth = app(CustomerAuthService::class);
        $started = $auth->beginSignup([
            'first_name' => 'Grace', 'last_name' => 'Ilunga',
            'email' => 'Grace@Example.test', 'phone' => '+243850000010',
        ]);

        $result = $auth->verifySignup('+243850000010', $started['code'], 'phone', $started['registration_id']);

        $user = $result['customer']->user;

        $this->assertNull($user->email_verified_at);
        // The real address stays on the customer record; the login account
        // carries a placeholder so it never blocks a staff invitation (NF-011).
        $this->assertSame('grace@example.test', $result['customer']->email);
        $this->assertStringEndsWith('@customers.tastylife.local', $user->email);
    }

    // --- Row 14 --------------------------------------------------------------

    #[Test]
    public function a_token_stops_working_after_thirty_days(): void
    {
        $user = User::factory()->owner()->create();
        $token = $user->createToken('portal')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        Carbon::setTestNow(now()->addDays(31));
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    // --- Row 29 --------------------------------------------------------------

    #[Test]
    public function a_reasonable_request_id_is_kept(): void
    {
        $this->getJson('/api/v1/health', ['X-Request-Id' => 'trace-abc-123'])
            ->assertHeader('X-Request-Id', 'trace-abc-123');
    }

    #[Test]
    public function a_hostile_request_id_is_replaced(): void
    {
        foreach (["evil\nInjected: header", str_repeat('a', 65), 'semi;colon', '<script>'] as $offered) {
            $response = $this->getJson('/api/v1/health', ['X-Request-Id' => $offered]);

            $this->assertNotSame($offered, $response->headers->get('X-Request-Id'));
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $response->headers->get('X-Request-Id'));
        }
    }

    // --- Rows 8 and 9 --------------------------------------------------------

    #[Test]
    public function browsing_is_rate_limited_per_address(): void
    {
        config(['services.rate_limits.discovery_per_minute' => 3]);

        $statuses = [];
        for ($i = 0; $i < 4; $i++) {
            $statuses[] = $this->getJson('/api/v1/customer/restaurants?lat=-4.33&lng=15.29')->status();
        }

        $this->assertSame(429, $statuses[3], json_encode($statuses));
    }

    #[Test]
    public function the_general_limit_applies_to_routes_with_no_limit_of_their_own(): void
    {
        $this->actingAs(User::factory()->owner()->create());

        $response = $this->getJson('/api/v1/auth/me');

        // The api limiter is switched on: its headers are present on a route
        // that declares no throttle of its own.
        $response->assertHeader('X-RateLimit-Limit', 120);
    }
}
