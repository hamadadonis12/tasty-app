<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CustomerAuthService;
use App\Application\Customers\OtpService;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Providers\SmsSender;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\OtpCode;
use App\Models\PendingRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class CustomerAuthTest extends TestCase
{
    use RefreshDatabase;

    private CustomerAuthService $auth;

    private OtpService $otp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);
        $this->auth = app(CustomerAuthService::class);
        $this->otp = app(OtpService::class);
    }

    protected function tearDown(): void
    {
        // Several tests move the clock forward; none may leave it there.
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function signupPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Jérôme',
            'last_name' => 'Kalala',
            'email' => 'jerome@example.test',
            'phone' => '+243850000001',
            'address' => [
                'label' => 'Home',
                'address' => 'Avenue Kasa-Vubu 45, Kintambo',
                'commune' => 'Kintambo',
                'building' => 'Immeuble Bolingo',
                'floor' => '3',
                'lat' => -4.33,
                'lng' => 15.29,
            ],
        ], $overrides);
    }

    // --- Phone normalisation -------------------------------------------------

    #[Test]
    public function the_same_person_typing_their_number_four_ways_is_one_account(): void
    {
        $forms = ['+243850000001', '243850000001', '0850000001', '+243 850 000 001'];

        foreach ($forms as $input) {
            $this->assertSame(
                '+243850000001',
                PhoneNumber::parse($input)->e164,
                "[$input] did not normalise",
            );
        }
    }

    #[Test]
    public function an_unusable_number_is_refused_with_a_field_error(): void
    {
        foreach (['', 'abc', '12'] as $bad) {
            try {
                PhoneNumber::parse($bad);
                $this->fail("[$bad] should not parse");
            } catch (DomainException $e) {
                $this->assertSame('VALIDATION_FAILED', $e->errorCode->value);
                $this->assertArrayHasKey('phone', $e->details);
            }
        }
    }

    // --- OTP security --------------------------------------------------------

    #[Test]
    public function only_a_hash_is_stored(): void
    {
        $result = $this->otp->issue(PhoneNumber::parse('+243850000001'), OtpPurpose::Login);
        $code = $result['code'];

        $record = OtpCode::sole();

        $this->assertNotSame($code, $record->code_hash);
        $this->assertTrue(Hash::check($code, $record->code_hash));
        // Hidden from serialisation, so it cannot leak through a resource that
        // happens to include the model.
        $this->assertArrayNotHasKey('code_hash', $record->toArray());
    }

    #[Test]
    public function a_code_is_single_use(): void
    {
        $phone = PhoneNumber::parse('+243850000001');
        $code = $this->otp->issue($phone, OtpPurpose::Login)['code'];

        $this->otp->verify($phone, OtpPurpose::Login, $code);

        // A code someone reads over a shoulder is worth one use at most.
        $this->expectException(DomainException::class);
        $this->otp->verify($phone, OtpPurpose::Login, $code);
    }

    #[Test]
    public function a_code_expires(): void
    {
        // Asserts the English wording; the API's default language is French.
        app()->setLocale('en');

        $phone = PhoneNumber::parse('+243850000001');
        $code = $this->otp->issue($phone, OtpPurpose::Login)['code'];

        Carbon::setTestNow(now()->addSeconds((int) config('otp.ttl_seconds') + 1));

        try {
            $this->otp->verify($phone, OtpPurpose::Login, $code);
            $this->fail('An expired code must not verify.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('expired', strtolower($e->getMessage().json_encode($e->details)));
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function attempts_are_limited_and_then_locked(): void
    {
        $phone = PhoneNumber::parse('+243850000001');
        $code = $this->otp->issue($phone, OtpPurpose::Login)['code'];
        $wrong = $code === '000000' ? '111111' : '000000';
        $max = (int) config('otp.max_attempts');

        for ($i = 1; $i < $max; $i++) {
            try {
                $this->otp->verify($phone, OtpPurpose::Login, $wrong);
            } catch (DomainException $e) {
                $this->assertSame($max - $i, $e->details['attempts_remaining']);
            }
        }

        try {
            $this->otp->verify($phone, OtpPurpose::Login, $wrong);
            $this->fail('It should have locked.');
        } catch (DomainException $e) {
            $this->assertSame('RATE_LIMITED', $e->errorCode->value);
        }

        // Even the correct code is refused once locked, or the limit is a
        // formality for anyone guessing.
        $this->expectException(DomainException::class);
        $this->otp->verify($phone, OtpPurpose::Login, $code);
    }

    #[Test]
    public function a_resend_is_rate_limited(): void
    {
        $phone = PhoneNumber::parse('+243850000001');
        $this->otp->issue($phone, OtpPurpose::Login);

        try {
            $this->otp->issue($phone, OtpPurpose::Login);
            $this->fail('An immediate resend should be refused.');
        } catch (DomainException $e) {
            // Otherwise "resend" is a free SMS button, and an easy way to make
            // someone's phone unusable.
            $this->assertSame('RATE_LIMITED', $e->errorCode->value);
            $this->assertGreaterThan(0, $e->details['retry_after_seconds']);
        }
    }

    #[Test]
    public function a_resend_after_the_cooldown_invalidates_the_previous_code(): void
    {
        $phone = PhoneNumber::parse('+243850000001');
        $first = $this->otp->issue($phone, OtpPurpose::Login)['code'];

        Carbon::setTestNow(now()->addSeconds((int) config('otp.resend_cooldown_seconds') + 1));

        $second = $this->otp->issue($phone, OtpPurpose::Login)['code'];

        // Only ever one live code, so requesting several does not widen the
        // window for guessing.
        try {
            $this->otp->verify($phone, OtpPurpose::Login, $first);
            $this->fail('The superseded code must stop working.');
        } catch (DomainException) {
            // expected
        }

        $this->assertNotNull($this->otp->verify($phone, OtpPurpose::Login, $second));

        Carbon::setTestNow();
    }

    #[Test]
    public function a_login_code_cannot_complete_a_registration(): void
    {
        $phone = PhoneNumber::parse('+243850000001');
        $loginCode = $this->otp->issue($phone, OtpPurpose::Login)['code'];

        // Purposes are separate, so a code obtained for one flow is useless in
        // the other.
        $this->expectException(DomainException::class);
        $this->otp->verify($phone, OtpPurpose::Signup, $loginCode);
    }

    #[Test]
    public function the_code_never_reaches_the_log(): void
    {
        $lines = [];
        Log::listen(function ($message) use (&$lines): void {
            $lines[] = $message->message.' '.json_encode($message->context);
        });

        $phone = PhoneNumber::parse('+243850000001');
        $code = $this->otp->issue($phone, OtpPurpose::Login)['code'];

        try {
            $this->otp->verify($phone, OtpPurpose::Login, '999999');
        } catch (DomainException) {
            // expected
        }

        foreach ($lines as $line) {
            $this->assertStringNotContainsString($code, $line, 'An OTP reached the log.');
            // And not the whole phone number either.
            $this->assertStringNotContainsString('+243850000001', $line);
        }
    }

    #[Test]
    public function production_never_returns_the_code_whatever_the_flag_says(): void
    {
        config(['otp.expose_in_responses' => true]);
        app()->detectEnvironment(fn () => 'production');

        $result = $this->otp->issue(PhoneNumber::parse('+243850000001'), OtpPurpose::Login);

        // The environment check comes first and is not configurable, because a
        // flag is exactly what gets copied between environments by accident.
        $this->assertNull($result['code']);

        app()->detectEnvironment(fn () => 'testing');
    }

    #[Test]
    public function staging_returns_the_code_only_when_its_settings_say_so(): void
    {
        app()->detectEnvironment(fn () => 'staging');

        try {
            // Staging sends no SMS, so a test build signs in with the code the
            // API hands back - when staging's settings turn that on.
            config(['otp.expose_in_responses' => true]);
            $shown = $this->otp->issue(PhoneNumber::parse('+243850000001'), OtpPurpose::Login);
            $this->assertMatchesRegularExpression('/^\d{'.config('otp.length').'}$/', (string) $shown['code']);

            // And not otherwise.
            config(['otp.expose_in_responses' => false]);
            $hidden = $this->otp->issue(PhoneNumber::parse('+243850000002'), OtpPurpose::Login);
            $this->assertNull($hidden['code']);
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }

    #[Test]
    public function the_response_says_honestly_that_no_sms_was_sent(): void
    {
        $result = $this->otp->issue(PhoneNumber::parse('+243850000001'), OtpPurpose::Login);

        // No provider is configured. Claiming otherwise would have the
        // customer waiting for a message that was never sent.
        $this->assertFalse($result['sent']);
        $this->assertTrue($result['simulated']);
    }

    // --- Signup ---------------------------------------------------------------

    #[Test]
    public function a_registration_is_not_an_account_until_the_code_is_verified(): void
    {
        $this->auth->beginSignup($this->signupPayload());

        // Nothing exists yet that could occupy the phone number or email.
        $this->assertSame(0, Customer::count());
        $this->assertSame(1, PendingRegistration::count());
    }

    #[Test]
    public function verifying_creates_the_customer_and_their_first_address(): void
    {
        $begin = $this->auth->beginSignup($this->signupPayload());
        $result = $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        $customer = $result['customer'];

        $this->assertSame('Jérôme', $customer->first_name);
        $this->assertSame('+243850000001', $customer->phone);
        $this->assertTrue($customer->isVerified());
        $this->assertNotEmpty($result['token']);

        $address = $result['address'];
        $this->assertNotNull($address);
        $this->assertSame('Home', $address->label);
        $this->assertSame('3', $address->floor);
        $this->assertTrue($address->is_default);

        // Derived server-side: it decides which restaurants are reachable.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{15}$/', $address->h3_cell);
    }

    #[Test]
    public function a_registered_number_is_sent_to_sign_in_only_after_proving_the_phone(): void
    {
        $begin = $this->auth->beginSignup($this->signupPayload());
        $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        Carbon::setTestNow(now()->addMinutes(5));

        // Starting looks exactly like it does for a new number (audit G-143).
        $again = $this->auth->beginSignup($this->signupPayload(['email' => 'other@example.test']));
        $fresh = $this->auth->beginSignup($this->signupPayload(['phone' => '+243850000055', 'email' => 'x@example.test']));
        $this->assertSame(array_keys($fresh), array_keys($again));

        try {
            $this->auth->verifySignup('+243850000001', $again['code'], 'customer-app', $again['registration_id']);
            $this->fail('A second registration for the same number should be refused.');
        } catch (DomainException $e) {
            $this->assertSame('use_login', $e->details['hint']);
        }

        Carbon::setTestNow();
    }

    #[Test]
    public function a_restarted_signup_cannot_take_over_the_real_persons_code(): void
    {
        // The real person starts signing up...
        $real = $this->auth->beginSignup($this->signupPayload());

        Carbon::setTestNow(now()->addMinutes(2));

        // ...a stranger restarts it for the same number with their own details.
        $stranger = $this->auth->beginSignup($this->signupPayload(['email' => 'stranger@example.test', 'first_name' => 'Stranger']));

        // The real person types the code their phone received, from their own
        // registration screen: it must not create the stranger's account.
        try {
            $this->auth->verifySignup('+243850000001', $stranger['code'], 'customer-app', $real['registration_id']);
            $this->fail('The code belongs to someone else\'s registration.');
        } catch (DomainException $e) {
            $this->assertArrayHasKey('code', $e->details);
        }

        $this->assertSame(0, Customer::count());

        Carbon::setTestNow();
    }

    #[Test]
    public function an_expired_registration_cannot_be_completed(): void
    {
        $begin = $this->auth->beginSignup($this->signupPayload());

        PendingRegistration::sole()->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->expectException(DomainException::class);
        $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);
    }

    // --- Login ----------------------------------------------------------------

    #[Test]
    public function an_existing_customer_signs_in_with_a_code(): void
    {
        $begin = $this->auth->beginSignup($this->signupPayload());
        $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        Carbon::setTestNow(now()->addMinutes(5));

        $request = $this->auth->requestLoginCode('0850000001');
        $result = $this->auth->verifyLoginCode('+243850000001', $request['code'], 'customer-app');

        $this->assertSame('jerome@example.test', $result['customer']->email);
        $this->assertNotEmpty($result['token']);

        Carbon::setTestNow();
    }

    #[Test]
    public function a_suspended_customer_gets_no_new_sign_in(): void
    {
        // Audit G-169.
        $begin = $this->auth->beginSignup($this->signupPayload());
        $signedUp = $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);
        $signedUp['customer']->user->forceFill(['suspended_at' => now(), 'suspended_reason' => 'Fraud review'])->save();

        Carbon::setTestNow(now()->addMinutes(5));
        $request = $this->auth->requestLoginCode('+243850000001');

        try {
            $this->auth->verifyLoginCode('+243850000001', $request['code'] ?? '000000', 'customer-app');
            $this->fail('A suspended account was signed in.');
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::AccountSuspended, $e->errorCode);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function a_customer_edits_their_name_and_email_on_the_server(): void
    {
        // Audit CA-28: edits used to stay on the phone.
        $begin = $this->auth->beginSignup($this->signupPayload());
        $result = $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        $this->withToken($result['token'])->patchJson('/api/v1/customer/me', [
            'first_name' => 'Jérôme', 'last_name' => 'Mbuyi', 'email' => 'Jerome.Mbuyi@Example.test',
        ])->assertOk()
            ->assertJsonPath('data.customer.name', 'Jérôme Mbuyi')
            ->assertJsonPath('data.customer.email', 'jerome.mbuyi@example.test');

        $this->assertSame('Jérôme Mbuyi', $result['customer']->user->fresh()->name);
    }

    #[Test]
    public function changing_email_does_not_say_whether_another_customer_has_it(): void
    {
        // Review L8: "already taken" let any customer test addresses.
        Customer::factory()->create(['phone' => '+243850000077', 'email' => 'someone@example.test']);
        $begin = $this->auth->beginSignup($this->signupPayload());
        $result = $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        $taken = $this->withToken($result['token'])->patchJson('/api/v1/customer/me', ['email' => 'Someone@Example.test'])->assertOk();
        $free = $this->withToken($result['token'])->patchJson('/api/v1/customer/me', ['email' => 'nobody@example.test'])->assertOk();

        $this->assertSame(array_keys($taken->json('data.customer')), array_keys($free->json('data.customer')));
        $this->assertSame('someone@example.test', Customer::where('phone', '+243850000077')->value('email'));
    }

    #[Test]
    public function signing_up_with_an_email_someone_else_gave_is_not_refused(): void
    {
        Customer::factory()->create(['phone' => '+243850000077', 'email' => 'shared@example.test']);

        $begin = $this->auth->beginSignup($this->signupPayload(['email' => 'shared@example.test']));
        $result = $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        $this->assertSame('shared@example.test', $result['customer']->fresh()->email);
    }

    #[Test]
    public function a_customer_account_does_not_take_the_email_away_from_staff_invitations(): void
    {
        // Audit NF-011.
        $begin = $this->auth->beginSignup($this->signupPayload(['email' => 'future.owner@example.test']));
        $result = $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        $this->assertStringEndsWith('@customers.tastylife.local', $result['customer']->user->fresh()->email);
        $this->assertSame('future.owner@example.test', $result['customer']->fresh()->email);
        $this->assertFalse(User::where('email', 'future.owner@example.test')->exists());
    }

    #[Test]
    public function requesting_a_code_does_not_reveal_whether_an_account_exists(): void
    {
        $begin = $this->auth->beginSignup($this->signupPayload());
        $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        Carbon::setTestNow(now()->addMinutes(5));

        $known = $this->auth->requestLoginCode('+243850000001');
        $unknown = $this->auth->requestLoginCode('+243859999999');

        // Identical shape, so the endpoint cannot be walked to find out which
        // numbers are customers.
        $this->assertSame(array_keys($known), array_keys($unknown));
        $this->assertSame($known['sent'], $unknown['sent']);
        $this->assertSame($known['simulated'], $unknown['simulated']);

        Carbon::setTestNow();
    }

    #[Test]
    public function a_correct_code_for_a_number_with_no_account_says_so(): void
    {
        $request = $this->auth->requestLoginCode('+243859999999');

        try {
            $this->auth->verifyLoginCode('+243859999999', $request['code'], 'customer-app');
            $this->fail('There is no account to sign into.');
        } catch (DomainException $e) {
            // Only reachable by someone holding the handset, so telling them
            // to register leaks nothing and is the only way they learn to.
            $this->assertSame('no_account', $e->details['hint']);
        }
    }

    #[Test]
    public function a_customer_account_carries_the_customer_role_and_no_other(): void
    {
        $begin = $this->auth->beginSignup($this->signupPayload());
        $result = $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        $user = $result['customer']->user;

        $this->assertTrue($user->hasRole('customer'));
        foreach (['tastylife_admin', 'restaurant_owner', 'restaurant_staff', 'driver'] as $other) {
            $this->assertFalse($user->hasRole($other));
        }
    }

    #[Test]
    public function signing_in_again_on_the_same_device_replaces_the_token(): void
    {
        $begin = $this->auth->beginSignup($this->signupPayload());
        $first = $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        Carbon::setTestNow(now()->addMinutes(5));
        $request = $this->auth->requestLoginCode('+243850000001');
        $second = $this->auth->verifyLoginCode('+243850000001', $request['code'], 'customer-app');

        $this->assertNotSame($first['token'], $second['token']);
        // One live token per device, so a lost handset cannot keep working.
        $this->assertSame(1, $first['customer']->user->fresh()->tokens()->count());

        Carbon::setTestNow();
    }

    // --- Demo sign-in (no SMS provider) ----------------------------------------------

    private function registered(): void
    {
        $begin = $this->auth->beginSignup($this->signupPayload());
        $this->auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);
        Carbon::setTestNow(now()->addMinutes(5));
    }

    private function wrongCodeFor(string $code): string
    {
        return $code === '123456' ? '654321' : '123456';
    }

    #[Test]
    public function without_demo_mode_a_wrong_code_is_still_refused(): void
    {
        $this->registered();
        $request = $this->auth->requestLoginCode('+243850000001');

        $this->expectException(DomainException::class);
        $this->auth->verifyLoginCode('+243850000001', $this->wrongCodeFor($request['code']), 'customer-app');
    }

    #[Test]
    public function demo_mode_signs_in_with_any_six_digit_code(): void
    {
        config(['otp.demo_accept_any_code' => true]);
        $this->registered();
        $request = $this->auth->requestLoginCode('+243850000001');

        $result = $this->auth->verifyLoginCode('+243850000001', $this->wrongCodeFor($request['code']), 'customer-app');

        $this->assertSame('jerome@example.test', $result['customer']->email);
        $this->assertNotEmpty($result['token']);
        Carbon::setTestNow();
    }

    #[Test]
    public function demo_mode_still_refuses_something_that_is_not_a_six_digit_code(): void
    {
        config(['otp.demo_accept_any_code' => true]);
        $this->registered();
        $this->auth->requestLoginCode('+243850000001');

        $refused = 0;

        foreach (['12345', '1234567', 'abcdef'] as $bad) {
            try {
                $this->auth->verifyLoginCode('+243850000001', $bad, 'customer-app');
                $this->fail("[$bad] was accepted");
            } catch (DomainException) {
                $refused++;
            }
        }

        $this->assertSame(3, $refused);
        Carbon::setTestNow();
    }

    #[Test]
    public function demo_mode_switches_itself_off_once_a_real_sms_provider_is_connected(): void
    {
        config(['otp.demo_accept_any_code' => true]);
        $this->registered();

        Queue::fake();
        $this->app->instance(SmsSender::class, new class implements SmsSender
        {
            public function send(string $e164Phone, string $message): array
            {
                return ['delivered' => true, 'simulated' => false, 'provider' => 'test'];
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'test';
            }
        });
        $this->app->forgetInstance(OtpService::class);
        $this->app->forgetInstance(CustomerAuthService::class);
        $auth = app(CustomerAuthService::class);

        $request = $auth->requestLoginCode('+243850000001');

        $this->expectException(DomainException::class);
        $auth->verifyLoginCode('+243850000001', $this->wrongCodeFor($request['code']), 'customer-app');
    }

    #[Test]
    public function demo_mode_is_ignored_on_a_production_server(): void
    {
        config(['otp.demo_accept_any_code' => true]);
        $this->registered();
        $request = $this->auth->requestLoginCode('+243850000001');

        $this->app['env'] = 'production';

        try {
            $this->expectException(DomainException::class);
            $this->auth->verifyLoginCode('+243850000001', $this->wrongCodeFor($request['code']), 'customer-app');
        } finally {
            $this->app['env'] = 'testing';
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function codes_are_not_sent_to_countries_tastylife_does_not_serve(): void
    {
        try {
            $this->auth->requestLoginCode('+447700900123');
            $this->fail('A code was sent to a UK number.');
        } catch (DomainException $e) {
            $this->assertSame('VALIDATION_FAILED', $e->errorCode->value);
        }
    }
}
