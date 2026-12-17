<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

/**
 * A correction by finance: money added to or taken from a customer's wallet
 * by hand, always with a reason, on the audit trail, and safe to retry (the
 * route's Idempotency-Key is the ledger key). Taking money is refused below
 * zero. Works whatever the switches say, so a balance can always be put
 * right.
 */
final class WalletAdjustments
{
    public function __construct(
        private readonly WalletLedger $ledger,
        private readonly WalletSettings $settings,
        private readonly WalletNotices $notices,
        private readonly AuditLogger $audit,
    ) {}

    public function adjust(Customer $customer, int $signedAmount, string $reason, User $admin, string $idempotencyKey): WalletTransaction
    {
        if ($signedAmount === 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['amount_centimes' => [__('Enter an amount other than zero.')]]);
        }

        $max = $this->settings->limit('adjustment_max_centimes');
        if ($max > 0 && abs($signedAmount) > $max) {
            throw DomainException::of(ErrorCode::WalletLimitReached, ['limit' => 'adjustment_max', 'max_centimes' => $max]);
        }

        $currency = $this->settings->currency();

        $transaction = DB::transaction(function () use ($customer, $signedAmount, $reason, $admin, $idempotencyKey, $currency): WalletTransaction {
            $transaction = $this->ledger->post(
                WalletTransaction::ADJUSTMENT,
                'adjustment-'.$admin->id.'-'.$idempotencyKey,
                $currency,
                [
                    [$this->ledger->customerAccount((int) $customer->id, $currency), $signedAmount],
                    [$this->ledger->platformAccount(WalletAccount::ADJUSTMENTS, $currency), -$signedAmount],
                ],
                ['actor_user_id' => (int) $admin->id, 'reason' => $reason, 'details' => ['direction' => $signedAmount > 0 ? 'credit' : 'debit']],
            );

            if ($transaction->wasRecentlyCreated) {
                $this->audit->record('wallet.adjusted', $customer, $admin, $reason, null, [
                    'amount_minor' => $signedAmount,
                    'currency' => $currency,
                    'transaction' => $transaction->public_id,
                ]);
            }

            return $transaction;
        });

        if ($transaction->wasRecentlyCreated) {
            $this->notices->tell((int) $customer->id, [
                EventBus::translatable('Wallet corrected'),
                EventBus::translatable('TastyLife corrected your wallet balance by :amount.'),
            ], ['amount' => ($signedAmount < 0 ? '-' : '+').WalletNotices::money(abs($signedAmount), $currency)], 'adjustment', $this->ledger->balanceFor((int) $customer->id, $currency), $currency);
        }

        return $transaction;
    }
}
