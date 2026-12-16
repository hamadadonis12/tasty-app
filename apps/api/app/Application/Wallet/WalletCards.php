<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Application\Audit\AuditLogger;
use App\Domain\Payments\CardGateway;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\WalletCard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Cards saved for top-ups (docs/ops/wallet.md). Only provider tokens: the
 * customer types the card on the card provider's own page, and TastyLife
 * keeps the token the provider gives back, with the brand, the last four
 * digits and the expiry. Never the card number or the security code.
 */
final class WalletCards
{
    public const MAX_CARDS = 5;

    public function __construct(
        private readonly CardGateway $gateway,
        private readonly WalletSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, WalletCard> */
    public function for(Customer $customer): Collection
    {
        return WalletCard::query()->where('customer_id', $customer->id)->whereNull('removed_at')->orderByDesc('id')->get();
    }

    /** @return array{setup_url: string, reference: string} */
    public function startSetup(Customer $customer): array
    {
        $this->settings->require('topups');

        if (! $this->gateway->available()) {
            throw DomainException::of(ErrorCode::ProviderNotConfigured, ['provider' => 'cards']);
        }

        if ($this->for($customer)->count() >= self::MAX_CARDS) {
            throw DomainException::of(ErrorCode::WalletLimitReached, ['limit' => 'cards', 'max' => self::MAX_CARDS]);
        }

        return $this->gateway->startSetup((string) $customer->public_id);
    }

    /**
     * The card provider's signed callback after a card was saved on its page.
     * False when it is not genuine (the caller answers 401).
     *
     * @param  array<string, string>  $headers
     */
    public function saveFromProvider(string $provider, string $rawBody, array $headers): bool
    {
        if ($provider !== $this->gateway->name()) {
            return false;
        }

        $card = $this->gateway->parseSetupCallback($rawBody, $headers);
        if ($card === null) {
            return false;
        }

        $customer = Customer::query()->where('public_id', $card['customer_id'])->first();
        if ($customer === null || preg_match('/^\d{4}$/', $card['last4']) !== 1 || $card['exp_month'] < 1 || $card['exp_month'] > 12) {
            return true;
        }

        try {
            $saved = WalletCard::query()->create([
                'customer_id' => $customer->id,
                'provider' => $provider,
                'provider_token' => $card['token'],
                'provider_token_hash' => hash_hmac('sha256', $card['token'], (string) config('app.key')),
                'brand' => mb_substr($card['brand'], 0, 24),
                'last4' => $card['last4'],
                'exp_month' => $card['exp_month'],
                'exp_year' => $card['exp_year'],
            ]);
        } catch (UniqueConstraintViolationException) {
            // The provider told us twice: saved once.
            return true;
        }

        $this->audit->record('wallet.card_saved', $saved, null, null, null, [
            'brand' => $saved->getAttribute('brand'), 'last4' => $saved->getAttribute('last4'),
        ]);

        return true;
    }

    public function remove(Customer $customer, string $cardPublicId): void
    {
        $card = WalletCard::query()->where('public_id', $cardPublicId)->where('customer_id', $customer->id)->whereNull('removed_at')->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        $card->forceFill(['removed_at' => now()])->save();
        $this->audit->record('wallet.card_removed', $card, null, null, null, ['last4' => $card->getAttribute('last4')]);
    }

    /** @return array<string, mixed> */
    public static function present(WalletCard $card): array
    {
        return [
            'id' => $card->public_id,
            'brand' => $card->getAttribute('brand'),
            'last4' => $card->getAttribute('last4'),
            'exp_month' => (int) $card->getAttribute('exp_month'),
            'exp_year' => (int) $card->getAttribute('exp_year'),
            'expired' => $card->isExpired(),
        ];
    }
}
