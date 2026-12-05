<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Domain\Payments\PaymentGateway;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Payment;

/**
 * No real gateway is configured outside local and testing.
 *
 * Starting a payment is refused, and no callback is ever accepted. Customers
 * keep paying the driver in cash, which is what the app offers until a
 * gateway exists.
 */
final class UnconfiguredPaymentGateway implements PaymentGateway
{
    public function initiate(Payment $payment, string $payerE164): array
    {
        throw DomainException::of(ErrorCode::ProviderNotConfigured, ['provider' => 'payments']);
    }

    public function refund(Payment $payment, string $idempotencyKey): array
    {
        throw DomainException::of(ErrorCode::ProviderNotConfigured, ['provider' => 'payments']);
    }

    public function parseCallback(string $rawBody, array $headers): ?array
    {
        return null;
    }

    public function name(): string
    {
        return 'unconfigured';
    }

    public function isSimulated(): bool
    {
        return false;
    }

    public function acceptsPayments(): bool
    {
        return false;
    }
}
