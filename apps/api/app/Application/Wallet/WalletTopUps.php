<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Application\Audit\AuditLogger;
use App\Application\Payments\PaymentService;
use App\Application\Realtime\EventBus;
use App\Domain\Payments\CardGateway;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\WalletAccount;
use App\Models\WalletCard;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Adding money to the wallet (docs/ops/wallet.md).
 *
 * By mobile money: a payment of its own (purpose wallet_topup) through the
 * same provider and the same signed callback as an order's payment; the
 * wallet is credited when the provider confirms the money, never before. By
 * a saved card, once a card provider is connected: charged at once, and
 * credited on the provider's success.
 *
 * Both are behind the wallet and top-up switches, and the top-up limits:
 * smallest and largest amount, the most per 24 hours, and the most a wallet
 * may hold.
 */
final class WalletTopUps
{
    public function __construct(
        private readonly WalletLedger $ledger,
        private readonly WalletSettings $settings,
        private readonly WalletNotices $notices,
    ) {}

    /** @return array{mobile_money: bool, card: bool, simulated: bool} */
    public function methods(): array
    {
        $gateway = app(PaymentGateway::class);
        $cards = app(CardGateway::class);

        return [
            'mobile_money' => $gateway->acceptsPayments(),
            'card' => $cards->available(),
            'simulated' => $gateway->isSimulated() || $cards->isSimulated(),
        ];
    }

    public function startMobileMoney(Customer $customer, PaymentMethod $method, string $phone, int $amount): Payment
    {
        $this->checkLimits($customer, $amount);

        if (! app(PaymentGateway::class)->acceptsPayments()) {
            throw DomainException::of(ErrorCode::PaymentMethodUnavailable, ['method' => $method->value]);
        }

        return app(PaymentService::class)->startTopUp($customer, $method, $phone, $amount, $this->settings->currency());
    }

    /**
     * Top up from a saved card. The idempotency key is the request's, so a
     * retried tap never charges the card twice.
     */
    public function withCard(Customer $customer, string $cardPublicId, int $amount, string $idempotencyKey): WalletTransaction
    {
        $this->checkLimits($customer, $amount);

        $gateway = app(CardGateway::class);
        if (! $gateway->available()) {
            throw DomainException::of(ErrorCode::ProviderNotConfigured, ['provider' => 'cards']);
        }

        $card = WalletCard::query()->where('public_id', $cardPublicId)->where('customer_id', $customer->id)->whereNull('removed_at')->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        if ($card->isExpired()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['card_id' => [__('This card has expired. Add another card.')]]);
        }

        $key = 'topup-card-'.$customer->id.'-'.$idempotencyKey;
        $done = WalletTransaction::query()->where('idempotency_key', $key)->first();
        if ($done !== null) {
            return $done;
        }

        $currency = $this->settings->currency();
        $result = $gateway->charge($card->provider_token, $amount, $currency, $key);

        if ($result['status'] !== 'succeeded') {
            app(AuditLogger::class)->record('wallet.card_topup_declined', $card, null, $result['failure_reason'], null, [
                'amount_minor' => $amount, 'currency' => $currency,
            ]);

            throw DomainException::of(ErrorCode::PaymentNotPossible, ['hint' => 'card_declined'], __('Your card was declined. Try another card or mobile money.'));
        }

        return $this->credit($customer->id, $amount, $currency, $key, null, [
            'card' => (string) $card->getAttribute('brand').' ••••'.$card->getAttribute('last4'),
            'provider_reference' => $result['reference'],
        ]);
    }

    /**
     * The provider confirmed a mobile-money top-up: the money goes into the
     * wallet, once. Called by PaymentService inside the callback's
     * transaction. Credited even when the switches were turned off since,
     * or the wallet would go over its maximum: the money has been received
     * and is the customer's.
     */
    public function paid(Payment $payment): void
    {
        $this->credit((int) $payment->customer_id, (int) $payment->amount_centimes, (string) $payment->currency, 'topup-'.$payment->public_id, (int) $payment->id, [
            'method' => $payment->method->value,
            'payer' => '••••'.$payment->payer_last4,
        ]);
    }

    /** @param  array<string, mixed>  $details */
    private function credit(int $customerId, int $amount, string $currency, string $key, ?int $paymentId, array $details): WalletTransaction
    {
        $transaction = DB::transaction(fn (): WalletTransaction => $this->ledger->post(
            WalletTransaction::TOPUP,
            $key,
            $currency,
            [
                [$this->ledger->customerAccount($customerId, $currency), $amount],
                [$this->ledger->platformAccount(WalletAccount::TOPUPS, $currency), -$amount],
            ],
            ['payment_id' => $paymentId, 'details' => $details],
        ));

        if ($transaction->wasRecentlyCreated) {
            $this->notices->tell($customerId, [
                EventBus::translatable('Wallet topped up'),
                EventBus::translatable(':amount was added to your wallet.'),
            ], ['amount' => WalletNotices::money($amount, $currency)], 'topup', $this->ledger->balanceFor($customerId, $currency), $currency);
        }

        return $transaction;
    }

    private function checkLimits(Customer $customer, int $amount): void
    {
        $this->settings->require('topups');

        $min = $this->settings->limit('topup.min_centimes');
        $max = $this->settings->limit('topup.max_centimes');

        if ($amount < $min || $amount > $max) {
            throw DomainException::of(ErrorCode::WalletLimitReached, ['limit' => $amount < $min ? 'topup_min' : 'topup_max', 'min_centimes' => $min, 'max_centimes' => $max]);
        }

        $currency = $this->settings->currency();
        $today = (int) WalletTransaction::query()
            ->join('wallet_entries', 'wallet_entries.wallet_transaction_id', '=', 'wallet_transactions.id')
            ->join('wallet_accounts', 'wallet_accounts.id', '=', 'wallet_entries.wallet_account_id')
            ->where('wallet_accounts.customer_id', $customer->id)
            ->where('wallet_transactions.type', WalletTransaction::TOPUP)
            ->where('wallet_transactions.created_at', '>=', now()->subDay())
            ->sum('wallet_entries.amount_centimes');
        // Top-ups still waiting for the provider count too.
        $waiting = (int) Payment::query()->where('customer_id', $customer->id)
            ->where('purpose', Payment::FOR_WALLET_TOPUP)
            ->whereIn('status', ['pending', 'processing'])
            ->sum('amount_centimes');

        $daily = $this->settings->limit('topup.daily_max_centimes');
        if ($daily > 0 && $today + $waiting + $amount > $daily) {
            throw DomainException::of(ErrorCode::WalletLimitReached, ['limit' => 'topup_daily', 'max_centimes' => $daily, 'left_centimes' => max(0, $daily - $today - $waiting)]);
        }

        $cap = $this->settings->limit('max_balance_centimes');
        if ($cap > 0 && $this->ledger->balanceFor((int) $customer->id, $currency) + $waiting + $amount > $cap) {
            throw DomainException::of(ErrorCode::WalletLimitReached, ['limit' => 'max_balance', 'max_centimes' => $cap]);
        }
    }
}
