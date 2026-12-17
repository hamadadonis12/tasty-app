<?php

declare(strict_types=1);

namespace App\Domain\Customers;

/**
 * Charging a phone for a TastyLife Plus membership (docs/ops/tastylife-plus.md).
 *
 * Customers keeps the memberships and may not call Payments
 * (docs/architecture/service-boundaries.md), so it states the question here
 * and Payments answers it (Payments\PlusPayments) through the same
 * mobile-money gateway orders use; the container joins the two. The outcome
 * comes back as an event (PlusPaymentSucceeded, PlusPaymentFailed). In
 * Domain so Payments implements it without importing Customers code.
 */
interface PlusCharges
{
    /** False while no mobile-money provider is connected. */
    public function available(): bool;

    /**
     * Ask the provider to charge the phone. The payment's id, and whether the
     * provider accepted the request ('processing') or refused it ('failed').
     *
     * @return array{payment_id: string, status: string}
     */
    public function charge(int $subscriptionId, int $customerId, int $amountMinor, string $currency, string $method, string $payerPhone): array;
}
