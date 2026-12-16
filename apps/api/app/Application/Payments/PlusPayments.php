<?php

declare(strict_types=1);

namespace App\Application\Payments;

use App\Domain\Customers\PlusCharges;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentStatus;

/**
 * Payments' answer to Customers' question "charge this phone for a
 * membership" (Domain\Customers\PlusCharges; docs/ops/tastylife-plus.md).
 * The same gateway and payment rules as an order's; it switches on by
 * itself once a provider is connected (PaymentGateway::acceptsPayments).
 */
final class PlusPayments implements PlusCharges
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly PaymentService $payments,
    ) {}

    public function available(): bool
    {
        return $this->gateway->acceptsPayments();
    }

    public function charge(int $subscriptionId, int $customerId, int $amountMinor, string $currency, string $method, string $payerPhone): array
    {
        $payment = $this->payments->startPlus($subscriptionId, $customerId, PaymentMethod::from($method), $payerPhone, $amountMinor, $currency);

        return [
            'payment_id' => (string) $payment->public_id,
            'status' => $payment->status === PaymentStatus::Failed ? 'failed' : 'processing',
        ];
    }
}
