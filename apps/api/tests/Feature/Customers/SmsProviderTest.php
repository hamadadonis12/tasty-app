<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\OtpService;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Providers\SmsSender;
use App\Domain\Shared\Exceptions\DomainException;
use App\Infrastructure\Sms\LoggingSmsSender;
use App\Infrastructure\Sms\UnconfiguredSmsSender;
use App\Models\OtpCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What happens when there is no SMS provider.
 *
 * A one-time code is the only thing between a phone number and an account, so
 * the answer has to differ by environment: a developer needs to work without a
 * provider, and a production deployment must not authenticate anyone it cannot
 * actually reach.
 */
final class SmsProviderTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function local_and_testing_get_the_simulated_sender(): void
    {
        $this->assertInstanceOf(LoggingSmsSender::class, app(SmsSender::class));
    }

    #[Test]
    public function the_simulated_sender_never_claims_delivery(): void
    {
        $result = app(SmsSender::class)->send('+243850000001', 'Your code is 123456.');

        // A customer told "we've sent you a code" who waits for a message that
        // was never sent has been lied to, and will blame the app.
        $this->assertFalse($result['delivered']);
        $this->assertTrue($result['simulated']);
    }

    #[Test]
    public function staging_gets_the_simulated_sender_and_can_issue_a_code(): void
    {
        // Staging has demo data and no SMS provider. Refusing there, as
        // production does, left nobody able to sign in to it by phone.
        app()->detectEnvironment(fn () => 'staging');
        app()->forgetInstance(SmsSender::class);
        app()->forgetInstance(OtpService::class);

        try {
            $this->assertInstanceOf(LoggingSmsSender::class, app(SmsSender::class));

            $issued = app(OtpService::class)->issue(PhoneNumber::parse('+243850000001'), OtpPurpose::Login);

            // And it still says plainly that no SMS went out.
            $this->assertFalse($issued['sent']);
            $this->assertTrue($issued['simulated']);
            $this->assertSame(1, OtpCode::count());
        } finally {
            app()->detectEnvironment(fn () => 'testing');
            app()->forgetInstance(SmsSender::class);
            app()->forgetInstance(OtpService::class);
        }
    }

    #[Test]
    public function production_refuses_to_send_rather_than_simulating(): void
    {
        app()->detectEnvironment(fn () => 'production');
        app()->forgetInstance(SmsSender::class);

        $sender = app(SmsSender::class);

        $this->assertInstanceOf(UnconfiguredSmsSender::class, $sender);
        $this->assertFalse($sender->isConfigured());

        try {
            $sender->send('+243850000001', 'Your code is 123456.');
            $this->fail('Production must not send through a simulated provider.');
        } catch (DomainException $e) {
            $this->assertSame('PROVIDER_NOT_CONFIGURED', $e->errorCode->value);
        } finally {
            app()->detectEnvironment(fn () => 'testing');
            app()->forgetInstance(SmsSender::class);
        }
    }

    #[Test]
    public function production_issues_no_code_at_all_when_it_cannot_send_one(): void
    {
        app()->detectEnvironment(fn () => 'production');
        app()->forgetInstance(SmsSender::class);
        app()->forgetInstance(OtpService::class);

        try {
            app(OtpService::class)->issue(PhoneNumber::parse('+243850000001'), OtpPurpose::Login);
            $this->fail('A code must not be issued when it cannot be delivered.');
        } catch (DomainException $e) {
            $this->assertSame('PROVIDER_NOT_CONFIGURED', $e->errorCode->value);
        }

        // And nothing was written: a deployment that cannot deliver a code
        // should not be accumulating live ones.
        $this->assertSame(0, OtpCode::count());

        app()->detectEnvironment(fn () => 'testing');
        app()->forgetInstance(SmsSender::class);
        app()->forgetInstance(OtpService::class);
    }

    #[Test]
    public function the_message_body_is_never_written_to_the_log(): void
    {
        $lines = [];
        Log::listen(function ($message) use (&$lines): void {
            $lines[] = $message->message.' '.json_encode($message->context);
        });

        app(SmsSender::class)->send('+243850000001', 'Your TastyLife sign-in code is 483920.');

        foreach ($lines as $line) {
            // The body carries the code during both sign-in and registration.
            $this->assertStringNotContainsString('483920', $line);
            // And the whole number is not a log line either.
            $this->assertStringNotContainsString('+243850000001', $line);
            // The last four are enough to match a support call to a record.
            $this->assertStringContainsString('0001', $line);
        }

        $this->assertNotEmpty($lines, 'The simulated sender should record that it did not send.');
    }
}
