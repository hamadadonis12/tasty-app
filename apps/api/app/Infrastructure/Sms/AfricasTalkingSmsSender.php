<?php

declare(strict_types=1);

namespace App\Infrastructure\Sms;

use App\Domain\Providers\SmsSender;
use App\Support\Resilience\Resilience;
use App\Support\Resilience\ServiceUnavailable;
use RuntimeException;

/**
 * SMS through Africa's Talking, the usual route to DR Congo's networks.
 *
 * Delivery is reported only when Africa's Talking says it accepted the
 * message for that number (status codes 100-102: processed, sent, queued).
 * Anything else throws, so the queued SendOtpSms job retries it rather than
 * a customer waiting for a code that was refused. The message body is never
 * logged or included in an exception - it carries the code.
 *
 * Configured with AFRICASTALKING_USERNAME, AFRICASTALKING_API_KEY and
 * optionally AFRICASTALKING_SENDER_ID; AFRICASTALKING_SANDBOX=true sends to
 * the sandbox, which delivers only to its simulator.
 */
final class AfricasTalkingSmsSender implements SmsSender
{
    private const ACCEPTED = [100, 101, 102];

    public function __construct(
        private readonly string $username,
        private readonly string $apiKey,
        private readonly ?string $senderId = null,
        private readonly bool $sandbox = false,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (string) config('services.africastalking.username'),
            (string) config('services.africastalking.api_key'),
            config('services.africastalking.sender_id') ?: null,
            (bool) config('services.africastalking.sandbox'),
        );
    }

    /**
     * Behind the "sms" circuit breaker, with short timeouts (audit G-96): a
     * provider that is down costs one quick refusal, and the queued job
     * retries later.
     */
    public function send(string $e164Phone, string $message): array
    {
        return app(Resilience::class)->guard('sms', fn (): array => $this->post($e164Phone, $message), Resilience::outage(...));
    }

    /** @return array{delivered: bool, simulated: bool, provider: string, reference: ?string} */
    private function post(string $e164Phone, string $message): array
    {
        $response = app(Resilience::class)->http()
            ->asForm()
            ->acceptJson()
            ->withHeaders(['apiKey' => $this->apiKey])
            ->post($this->endpoint(), array_filter([
                'username' => $this->username,
                'to' => $e164Phone,
                'message' => $message,
                'from' => $this->senderId,
            ]));

        if (ServiceUnavailable::isOutage($response)) {
            throw new ServiceUnavailable("Africa's Talking is failing (HTTP {$response->status()}).");
        }

        if (! $response->successful()) {
            throw new RuntimeException("Africa's Talking refused the request (HTTP {$response->status()}).");
        }

        $recipient = $response->json('SMSMessageData.Recipients.0');
        $status = (int) ($recipient['statusCode'] ?? 0);

        if (! in_array($status, self::ACCEPTED, true)) {
            $reason = (string) ($recipient['status'] ?? $response->json('SMSMessageData.Message') ?? 'no recipient');

            throw new RuntimeException("Africa's Talking did not accept the message: {$reason}.");
        }

        return [
            'delivered' => true,
            'simulated' => false,
            'provider' => $this->name(),
            'reference' => $recipient['messageId'] ?? null,
        ];
    }

    public function isConfigured(): bool
    {
        return $this->username !== '' && $this->apiKey !== '';
    }

    public function name(): string
    {
        return 'africastalking';
    }

    private function endpoint(): string
    {
        return $this->sandbox
            ? 'https://api.sandbox.africastalking.com/version1/messaging'
            : 'https://api.africastalking.com/version1/messaging';
    }
}
