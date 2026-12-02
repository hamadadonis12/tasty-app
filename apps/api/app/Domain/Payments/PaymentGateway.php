<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Models\Payment;

/**
 * A mobile-money provider.
 *
 * Starting a payment asks the provider to prompt the customer's phone; the
 * outcome arrives later as a callback. An adapter for M-Pesa, Orange Money,
 * Airtel Money or an aggregator implements this, plus its own callback
 * verification in parseCallback - which must refuse anything it cannot
 * authenticate.
 */
interface PaymentGateway
{
    /**
     * @return array{reference: string, accepted: bool, failure_reason: ?string}
     */
    public function initiate(Payment $payment, string $payerE164): array;

    /**
     * Authenticate and read a callback. Null means "not genuine": the caller
     * answers 401 and changes nothing.
     *
     * amount_centimes and currency are what the provider says was paid, as
     * the provider reports them (audit NF-024). A success whose amount or
     * currency is missing or differs from the payment is never applied as
     * paid - PaymentService checks this for every gateway - so an adapter
     * must pass them through rather than copy them from the payment.
     *
     * @param  array<string, string>  $headers  lower-cased header names
     * @return array{event_id: string, reference: string, outcome: 'succeeded'|'failed', reason: ?string, amount_centimes: ?int, currency: ?string}|null
     */
    public function parseCallback(string $rawBody, array $headers): ?array;

    public function name(): string;

    /** True when no money really moves. */
    public function isSimulated(): bool;
}
