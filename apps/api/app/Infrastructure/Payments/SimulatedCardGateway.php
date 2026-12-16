<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Domain\Payments\CardGateway;
use Illuminate\Support\Str;

/**
 * A card provider that moves no money, for local work and tests. Its setup
 * callback is signed like a real provider's and goes through the same
 * endpoint. A charge of an amount ending in 13 is declined, so the failure
 * path can be tried.
 */
final class SimulatedCardGateway implements CardGateway
{
    public function __construct(private readonly string $secret, private readonly int $tolerance) {}

    public static function fromConfig(): self
    {
        return new self((string) config('wallet.card_simulated_secret'), (int) config('payments.webhook_tolerance_seconds'));
    }

    public function name(): string
    {
        return 'simulated_cards';
    }

    public function available(): bool
    {
        return true;
    }

    public function isSimulated(): bool
    {
        return true;
    }

    public function startSetup(string $customerPublicId): array
    {
        $reference = 'SIMCARD-'.Str::uuid();

        return ['setup_url' => rtrim((string) config('app.url'), '/').'/simulated-card-setup/'.$reference, 'reference' => $reference];
    }

    public function parseSetupCallback(string $rawBody, array $headers): ?array
    {
        if (! WebhookSignature::verify($rawBody, $headers['x-tastylife-signature'] ?? null, $this->secret, $this->tolerance)) {
            return null;
        }

        $body = json_decode($rawBody, true);

        if (! is_array($body) || ! isset($body['reference'], $body['customer_id'], $body['token'], $body['brand'], $body['last4'], $body['exp_month'], $body['exp_year'])) {
            return null;
        }

        return [
            'reference' => (string) $body['reference'],
            'customer_id' => (string) $body['customer_id'],
            'token' => (string) $body['token'],
            'brand' => (string) $body['brand'],
            'last4' => (string) $body['last4'],
            'exp_month' => (int) $body['exp_month'],
            'exp_year' => (int) $body['exp_year'],
        ];
    }

    /**
     * A setup callback as the simulated provider would send it.
     *
     * @param  array<string, mixed>  $card
     * @return array{body: string, headers: array<string, string>}
     */
    public function setupCallback(array $card): array
    {
        $body = (string) json_encode($card);

        return ['body' => $body, 'headers' => ['x-tastylife-signature' => WebhookSignature::sign($body, $this->secret)]];
    }

    public function charge(string $token, int $amountCentimes, string $currency, string $idempotencyKey): array
    {
        if ($amountCentimes % 100 === 13) {
            return ['status' => 'failed', 'reference' => null, 'failure_reason' => 'declined'];
        }

        return ['status' => 'succeeded', 'reference' => 'SIMCH-'.substr(hash('sha256', $idempotencyKey), 0, 24), 'failure_reason' => null];
    }
}
