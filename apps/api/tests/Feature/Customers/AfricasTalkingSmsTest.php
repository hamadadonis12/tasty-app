<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Domain\Providers\SmsSender;
use App\Infrastructure\Sms\AfricasTalkingSmsSender;
use App\Infrastructure\Sms\UnconfiguredSmsSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The real SMS adapter, against a faked Africa's Talking.
 *
 * What matters is what it claims: delivery only when the provider accepted
 * the message for that number, and an exception otherwise so the queued job
 * retries instead of a customer waiting for a code that was refused.
 */
final class AfricasTalkingSmsTest extends TestCase
{
    private function sender(bool $sandbox = false): AfricasTalkingSmsSender
    {
        return new AfricasTalkingSmsSender('tastylife', 'secret-key', 'TASTYLIFE', $sandbox);
    }

    private function accepted(int $statusCode = 101): array
    {
        return ['SMSMessageData' => [
            'Message' => 'Sent to 1/1',
            'Recipients' => [[
                'statusCode' => $statusCode,
                'number' => '+243850000001',
                'status' => $statusCode === 101 ? 'Success' : 'InvalidPhoneNumber',
                'messageId' => 'ATXid_abc123',
            ]],
        ]];
    }

    #[Test]
    public function an_accepted_message_is_reported_as_delivered(): void
    {
        Http::fake(['api.africastalking.com/*' => Http::response($this->accepted())]);

        $result = $this->sender()->send('+243850000001', 'Your code is 123456.');

        $this->assertSame(
            ['delivered' => true, 'simulated' => false, 'provider' => 'africastalking', 'reference' => 'ATXid_abc123'],
            $result,
        );

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.africastalking.com/version1/messaging'
            && $request->hasHeader('apiKey', 'secret-key')
            && $request['username'] === 'tastylife'
            && $request['to'] === '+243850000001'
            && $request['from'] === 'TASTYLIFE');
    }

    #[Test]
    public function a_refused_number_throws_so_the_job_retries(): void
    {
        Http::fake(['*' => Http::response($this->accepted(403))]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('InvalidPhoneNumber');

        $this->sender()->send('+243850000001', 'Your code is 123456.');
    }

    #[Test]
    public function a_failed_request_throws_without_the_message_in_it(): void
    {
        Http::fake(['*' => Http::response('Unauthorized', 401)]);

        try {
            $this->sender()->send('+243850000001', 'Your code is 654321.');
            $this->fail('A 401 should not count as sent.');
        } catch (RuntimeException $e) {
            // The body carries the code; an exception ends up in logs.
            $this->assertStringNotContainsString('654321', $e->getMessage());
            $this->assertStringContainsString('401', $e->getMessage());
        }
    }

    #[Test]
    public function the_sandbox_uses_the_sandbox_host(): void
    {
        Http::fake(['api.sandbox.africastalking.com/*' => Http::response($this->accepted())]);

        $this->sender(sandbox: true)->send('+243850000001', 'Hello');

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.sandbox.africastalking.com/'));
    }

    #[Test]
    public function choosing_africastalking_with_credentials_selects_it_in_every_environment(): void
    {
        config([
            'services.sms.driver' => 'africastalking',
            'services.africastalking.username' => 'tastylife',
            'services.africastalking.api_key' => 'secret-key',
        ]);
        app()->detectEnvironment(fn () => 'production');
        app()->forgetInstance(SmsSender::class);

        $this->assertInstanceOf(AfricasTalkingSmsSender::class, app(SmsSender::class));
        $this->assertTrue(app(SmsSender::class)->isConfigured());
    }

    #[Test]
    public function choosing_it_without_credentials_still_fails_closed_in_production(): void
    {
        config(['services.sms.driver' => 'africastalking', 'services.africastalking.api_key' => '']);
        app()->detectEnvironment(fn () => 'production');
        app()->forgetInstance(SmsSender::class);

        $this->assertInstanceOf(UnconfiguredSmsSender::class, app(SmsSender::class));
    }
}
