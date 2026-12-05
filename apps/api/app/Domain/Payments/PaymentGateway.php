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
     * Give a succeeded payment's money back, in full (tracker RM-21).
     *
     * The idempotency key is the same for every attempt at the same refund,
     * so a provider that supports one never pays out twice when a retry
     * follows a lost answer. "succeeded" means the provider has returned the
     * money; "pending" means it accepted the request and reports the end of
     * it later, as a callback with the outcome "refunded"; "failed" means it
     * refused, and operations settles it by hand.
     *
     * @return array{reference: ?string, status: 'succeeded'|'pending'|'failed', failure_reason: ?string}
     */
    public function refund(Payment $payment, string $idempotencyKey): array;

    /**
     * Authenticate and read a callback. Null means "not genuine": the caller
     * answers 401 and changes nothing.
     *
     * amount_centimes and currency are what the provider says was paid (or,
     * for "refunded", given back), as the provider reports them (audit
     * NF-024). A success whose amount or currency is missing or differs from
     * the payment is never applied as paid - PaymentService checks this for
     * every gateway - so an adapter must pass them through rather than copy
     * them from the payment.
     *
     * @param  array<string, string>  $headers  lower-cased header names
     * @return array{event_id: string, reference: string, outcome: 'succeeded'|'failed'|'refunded', reason: ?string, amount_centimes: ?int, currency: ?string}|null
     */
    public function parseCallback(string $rawBody, array $headers): ?array;

    public function name(): string;

    /** True when no money really moves. */
    public function isSimulated(): bool;

    /** False when no provider is connected and every payment would be refused. */
    public function acceptsPayments(): bool;
}
