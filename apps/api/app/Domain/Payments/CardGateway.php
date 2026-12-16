<?php

declare(strict_types=1);

namespace App\Domain\Payments;

/**
 * A card provider, for saved cards and wallet top-ups by card
 * (docs/ops/wallet.md). None is connected yet; config wallet.card_gateway
 * picks one once there is a contract.
 *
 * The customer types their card on the provider's own page (startSetup
 * gives its address); the provider then tells TastyLife, by a signed
 * callback, the token it keeps for the card with its brand, last four
 * digits and expiry. The card number and security code never reach
 * TastyLife, and nothing here may ever accept them.
 */
interface CardGateway
{
    public function name(): string;

    /** False when no provider is connected: cards are hidden in the app. */
    public function available(): bool;

    public function isSimulated(): bool;

    /**
     * Start saving a card: where to send the customer, and the reference the
     * provider's callback will carry.
     *
     * @return array{setup_url: string, reference: string}
     */
    public function startSetup(string $customerPublicId): array;

    /**
     * Authenticate and read the provider's callback after a card was saved.
     * Null means "not genuine": the caller answers 401 and changes nothing.
     *
     * @param  array<string, string>  $headers  lower-cased header names
     * @return array{reference: string, customer_id: string, token: string, brand: string, last4: string, exp_month: int, exp_year: int}|null
     */
    public function parseSetupCallback(string $rawBody, array $headers): ?array;

    /**
     * Charge a saved card. The idempotency key is the same for every attempt
     * at the same charge, so a retry never charges twice.
     *
     * @return array{status: 'succeeded'|'failed', reference: ?string, failure_reason: ?string}
     */
    public function charge(string $token, int $amountCentimes, string $currency, string $idempotencyKey): array;
}
