<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\WalletAccount;
use App\Models\WalletEntry;
use App\Models\WalletTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The wallet's double-entry ledger (docs/ops/wallet.md).
 *
 * The only class that writes wallet_transactions, wallet_entries and
 * wallet_accounts.balance_centimes. Every movement is one transaction whose
 * lines add up to zero, posted inside one database transaction:
 *
 *  1. a movement already posted under the same idempotency key is returned
 *     as it is (and a different movement under a used key is refused);
 *  2. the accounts it touches are locked, always in id order, so two
 *     movements on the same accounts queue instead of deadlocking;
 *  3. under those locks the key is checked again, each new balance is
 *     worked out, and a customer account that would go below zero is
 *     refused (WALLET_INSUFFICIENT_FUNDS) - two transfers sent at the same
 *     instant cannot spend the same money twice;
 *  4. the transaction, its lines (each with the balance after it) and the
 *     new balances are written together.
 *
 * Sign: a positive line adds to an account, a negative one takes from it.
 * Customer accounts hold what TastyLife owes customers; the platform
 * accounts are the other side, so the sum of every account is always zero
 * and the money owed to customers equals minus the platform accounts.
 */
final class WalletLedger
{
    public function __construct(private readonly WalletSettings $settings) {}

    /** The customer's account in this currency, opened on first use. */
    public function customerAccount(int $customerId, ?string $currency = null): WalletAccount
    {
        $currency ??= $this->settings->currency();

        return $this->open(['kind' => WalletAccount::CUSTOMER, 'customer_id' => $customerId, 'currency' => $currency],
            fn () => WalletAccount::query()->where('customer_id', $customerId)->where('currency', $currency)->first());
    }

    public function platformAccount(string $code, ?string $currency = null): WalletAccount
    {
        $currency ??= $this->settings->currency();

        return $this->open(['kind' => WalletAccount::PLATFORM, 'code' => $code, 'currency' => $currency],
            fn () => WalletAccount::query()->where('code', $code)->where('currency', $currency)->first());
    }

    /** What the customer holds in the wallet currency; 0 before any movement. */
    public function balanceFor(int $customerId, ?string $currency = null): int
    {
        return (int) WalletAccount::query()
            ->where('customer_id', $customerId)
            ->where('currency', $currency ?? $this->settings->currency())
            ->value('balance_centimes');
    }

    /**
     * Post one movement.
     *
     * @param  list<array{0: WalletAccount, 1: int}>  $lines  [account, signed amount]
     * @param  array{order_id?: ?int, payment_id?: ?int, transfer_id?: ?int, actor_user_id?: ?int, reason?: ?string, details?: ?array<string, mixed>}  $links
     * @param  list<int>  $capAccounts  customer accounts whose balance may not go over the wallet's maximum
     */
    public function post(string $type, string $idempotencyKey, string $currency, array $lines, array $links = [], array $capAccounts = []): WalletTransaction
    {
        if (! in_array($type, WalletTransaction::TYPES, true)) {
            throw new \InvalidArgumentException("Unknown wallet transaction type {$type}.");
        }

        $sum = 0;
        $amount = 0;
        foreach ($lines as [$account, $delta]) {
            if ($delta === 0) {
                throw new \InvalidArgumentException('A wallet line cannot be zero.');
            }
            if ($account->currency !== $currency) {
                throw DomainException::of(ErrorCode::CurrencyMismatch);
            }
            $sum += $delta;
            $amount += max(0, $delta);
        }

        if ($sum !== 0 || count($lines) < 2) {
            throw new \LogicException('A wallet transaction needs two or more lines that add up to zero.');
        }

        $existing = $this->existing($idempotencyKey, $type, $amount);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($type, $idempotencyKey, $currency, $lines, $links, $amount, $capAccounts): WalletTransaction {
                $ids = array_values(array_unique(array_map(fn (array $line): int => (int) $line[0]->id, $lines)));
                sort($ids);

                // In id order, every time: two movements on the same two
                // accounts take them in the same order and cannot deadlock.
                $locked = WalletAccount::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                // Someone else posted this key while we waited for the locks.
                $existing = $this->existing($idempotencyKey, $type, $amount);
                if ($existing !== null) {
                    return $existing;
                }

                $balances = $locked->map(fn (WalletAccount $a): int => (int) $a->balance_centimes)->all();
                $after = [];
                foreach ($lines as $i => [$account, $delta]) {
                    $balances[$account->id] += $delta;
                    $after[$i] = $balances[$account->id];
                }

                $max = $this->settings->limit('max_balance_centimes');
                foreach ($locked as $id => $account) {
                    if ($account->kind !== WalletAccount::CUSTOMER) {
                        continue;
                    }
                    if ($balances[$id] < 0) {
                        throw DomainException::of(ErrorCode::WalletInsufficientFunds, [
                            'balance_centimes' => (int) $account->balance_centimes,
                        ]);
                    }
                    if (in_array($id, $capAccounts, true) && $max > 0 && $balances[$id] > $max && $balances[$id] > (int) $account->balance_centimes) {
                        throw DomainException::of(ErrorCode::WalletLimitReached, ['limit' => 'max_balance', 'max_centimes' => $max]);
                    }
                }

                $transaction = WalletTransaction::query()->create([
                    'type' => $type,
                    'idempotency_key' => $idempotencyKey,
                    'currency' => $currency,
                    'amount_centimes' => $amount,
                    'order_id' => $links['order_id'] ?? null,
                    'payment_id' => $links['payment_id'] ?? null,
                    'transfer_id' => $links['transfer_id'] ?? null,
                    'actor_user_id' => $links['actor_user_id'] ?? null,
                    'reason' => $links['reason'] ?? null,
                    'details' => $links['details'] ?? null,
                    'created_at' => now(),
                ]);

                foreach ($lines as $i => [$account, $delta]) {
                    WalletEntry::query()->create([
                        'wallet_transaction_id' => $transaction->id,
                        'wallet_account_id' => $account->id,
                        'amount_centimes' => $delta,
                        'currency' => $currency,
                        'balance_after_centimes' => $after[$i],
                        'created_at' => now(),
                    ]);
                }

                foreach ($ids as $id) {
                    WalletAccount::query()->whereKey($id)->update(['balance_centimes' => $balances[$id], 'updated_at' => now()]);
                }

                return $transaction;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same key posted at the same instant on accounts this one
            // did not share: the other one won, and is the answer.
            return $this->existing($idempotencyKey, $type, $amount) ?? throw $e;
        }
    }

    /**
     * Whether the cached balances still equal the sum of their entries, and
     * every transaction adds up to zero. Used by `wallet:check` and tests.
     *
     * @return list<string> what does not match; empty when all is well
     */
    public function check(): array
    {
        $problems = [];

        $drift = DB::select('select a.id, a.balance_centimes, coalesce(sum(e.amount_centimes), 0) as total
            from wallet_accounts a left join wallet_entries e on e.wallet_account_id = a.id
            group by a.id, a.balance_centimes having a.balance_centimes <> coalesce(sum(e.amount_centimes), 0)');
        foreach ($drift as $row) {
            $problems[] = "account {$row->id}: balance {$row->balance_centimes}, entries {$row->total}";
        }

        $unbalanced = DB::select('select wallet_transaction_id, sum(amount_centimes) as total from wallet_entries
            group by wallet_transaction_id having sum(amount_centimes) <> 0');
        foreach ($unbalanced as $row) {
            $problems[] = "transaction {$row->wallet_transaction_id}: lines add up to {$row->total}";
        }

        return $problems;
    }

    private function existing(string $key, string $type, int $amount): ?WalletTransaction
    {
        $found = WalletTransaction::query()->where('idempotency_key', $key)->first();

        if ($found !== null && ($found->type !== $type || (int) $found->amount_centimes !== $amount)) {
            throw DomainException::of(ErrorCode::IdempotencyKeyReused);
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  callable(): ?WalletAccount  $find
     */
    private function open(array $attributes, callable $find): WalletAccount
    {
        $found = $find();
        if ($found !== null) {
            return $found;
        }

        try {
            // A savepoint: a clash with a request opening the same account
            // at the same instant must not abort the caller's transaction.
            return DB::transaction(fn (): WalletAccount => WalletAccount::query()->create($attributes + ['balance_centimes' => 0]));
        } catch (UniqueConstraintViolationException $e) {
            return $find() ?? throw $e;
        }
    }
}
