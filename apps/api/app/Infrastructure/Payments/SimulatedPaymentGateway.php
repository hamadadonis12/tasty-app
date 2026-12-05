<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Domain\Payments\PaymentGateway;
use App\Models\Payment;
use Illuminate\Support\Str;

/**
 * A gateway that moves no money, for local work and tests.
 *
 * Starting a payment is accepted at once; the outcome arrives as a signed
 * callback, sent by `php artisan payments:simulate`, through exactly the same
 * endpoint and verification a real provider's would. Every payment it touches
 * is marked simulated in the API, so nothing can present it as a real charge.
 */
final class SimulatedPaymentGateway implements PaymentGateway
{
    public function __construct(private readonly string $secret, private readonly int $tolerance) {}

    public static function fromConfig(): self
    {
        return new self((string) config('payments.simulated.webhook_secret'), (int) config('payments.webhook_tolerance_seconds'));
    }

    public function initiate(Payment $payment, string $payerE164): array
    {
        return ['reference' => 'SIM-'.Str::uuid(), 'accepted' => true, 'failure_reason' => null];
    }

    /**
     * Refunds are given back at once, under a reference made from the
     * idempotency key, so asking twice for the same refund answers the same.
     */
    public function refund(Payment $payment, string $idempotencyKey): array
    {
        return ['reference' => 'SIM-RF-'.substr(hash('sha256', $idempotencyKey), 0, 24), 'status' => 'succeeded', 'failure_reason' => null];
    }

    public function parseCallback(string $rawBody, array $headers): ?array
    {
        if (! WebhookSignature::verify($rawBody, $headers['x-tastylife-signature'] ?? null, $this->secret, $this->tolerance)) {
            return null;
        }

        $body = json_decode($rawBody, true);

        if (! is_array($body) || ! isset($body['event_id'], $body['reference'], $body['outcome'])
            || ! in_array($body['outcome'], ['succeeded', 'failed', 'refunded'], true)) {
            return null;
        }

        return [
            'event_id' => (string) $body['event_id'],
            'reference' => (string) $body['reference'],
            'outcome' => $body['outcome'],
            'reason' => isset($body['reason']) ? (string) $body['reason'] : null,
            'amount_centimes' => isset($body['amount_centimes']) && is_int($body['amount_centimes']) ? $body['amount_centimes'] : null,
            'currency' => isset($body['currency']) && is_string($body['currency']) ? strtoupper($body['currency']) : null,
        ];
    }

    /**
     * A callback as the simulated provider would send it.
     *
     * @return array{body: string, headers: array<string, string>}
     */
    public function callbackFor(Payment $payment, string $outcome, ?string $reason = null): array
    {
        $body = (string) json_encode([
            'event_id' => (string) Str::uuid(),
            'reference' => $payment->provider_reference,
            'outcome' => $outcome,
            'reason' => $reason,
            // What was paid, as a real provider reports it (audit NF-024).
            'amount_centimes' => $payment->amount_centimes,
            'currency' => $payment->currency,
        ]);

        return ['body' => $body, 'headers' => ['x-tastylife-signature' => WebhookSignature::sign($body, $this->secret)]];
    }

    public function name(): string
    {
        return 'simulated';
    }

    public function isSimulated(): bool
    {
        return true;
    }

    public function acceptsPayments(): bool
    {
        return true;
    }
}
