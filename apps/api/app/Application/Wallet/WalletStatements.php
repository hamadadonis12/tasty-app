<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Application\Customers\ReviewerShortNames;
use App\Models\Customer;
use App\Models\Order;
use App\Models\WalletEntry;
use App\Models\WalletTransaction;
use App\Models\WalletTransfer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A customer's wallet lines, newest first, for the app's history and the
 * admin console's customer page. Read from the ledger itself: the balance
 * after each line is the one written with it.
 */
final class WalletStatements
{
    /** What the app's filter chips ask for => the ledger types (and direction). */
    public const FILTERS = ['topup', 'payment', 'refund', 'sent', 'received', 'adjustment'];

    /**
     * @param  array{kind?: ?string, from?: ?string, to?: ?string}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function history(int $customerId, string $currency, array $filters, int $perPage, bool $forStaff = false): LengthAwarePaginator
    {
        $query = WalletEntry::query()
            ->join('wallet_accounts', 'wallet_accounts.id', '=', 'wallet_entries.wallet_account_id')
            ->join('wallet_transactions', 'wallet_transactions.id', '=', 'wallet_entries.wallet_transaction_id')
            ->where('wallet_accounts.customer_id', $customerId)
            ->where('wallet_accounts.currency', $currency)
            ->select('wallet_entries.*', 'wallet_transactions.type', 'wallet_transactions.public_id as transaction_public_id',
                'wallet_transactions.order_id', 'wallet_transactions.transfer_id', 'wallet_transactions.reason',
                'wallet_transactions.details', 'wallet_transactions.actor_user_id')
            ->orderByDesc('wallet_entries.id');

        match ($filters['kind'] ?? null) {
            'topup' => $query->where('wallet_transactions.type', WalletTransaction::TOPUP),
            'payment' => $query->where('wallet_transactions.type', WalletTransaction::ORDER_PAYMENT),
            'refund' => $query->where('wallet_transactions.type', WalletTransaction::ORDER_REFUND),
            'sent' => $query->whereIn('wallet_transactions.type', [WalletTransaction::TRANSFER, WalletTransaction::TRANSFER_REVERSAL])->where('wallet_entries.amount_centimes', '<', 0),
            'received' => $query->whereIn('wallet_transactions.type', [WalletTransaction::TRANSFER, WalletTransaction::TRANSFER_REVERSAL])->where('wallet_entries.amount_centimes', '>', 0),
            'adjustment' => $query->where('wallet_transactions.type', WalletTransaction::ADJUSTMENT),
            default => null,
        };

        if (! empty($filters['from'])) {
            $query->where('wallet_entries.created_at', '>=', Carbon::parse((string) $filters['from'])->startOfDay());
        }
        if (! empty($filters['to'])) {
            $query->where('wallet_entries.created_at', '<=', Carbon::parse((string) $filters['to'])->endOfDay());
        }

        $page = $query->paginate($perPage);
        $rows = $page->getCollection();

        $orders = Order::query()->whereIn('id', $rows->pluck('order_id')->filter()->unique()->all())->get(['id', 'public_id', 'reference', 'restaurant_name'])->keyBy('id');
        $transfers = WalletTransfer::query()->whereIn('id', $rows->pluck('transfer_id')->filter()->unique()->all())->get()->keyBy('id');
        $people = Customer::query()->whereIn('id', $transfers->flatMap(fn (WalletTransfer $t): array => [$t->sender_customer_id, $t->recipient_customer_id])->unique()->all())
            ->get(['id', 'public_id', 'first_name', 'last_name'])->keyBy('id');

        $page->setCollection($rows->map(fn (WalletEntry $entry): array => $this->line($entry, $orders, $transfers, $people, $customerId, $forStaff)));

        return $page;
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @param  Collection<int, WalletTransfer>  $transfers
     * @param  Collection<int, Customer>  $people
     * @return array<string, mixed>
     */
    private function line(WalletEntry $entry, Collection $orders, Collection $transfers, Collection $people, int $customerId, bool $forStaff): array
    {
        $type = (string) $entry->getAttribute('type');
        $amount = (int) $entry->amount_centimes;
        $order = $orders->get($entry->getAttribute('order_id'));
        $transfer = $transfers->get($entry->getAttribute('transfer_id'));
        $other = null;
        if ($transfer !== null) {
            $otherId = $transfer->sender_customer_id === $customerId ? $transfer->recipient_customer_id : $transfer->sender_customer_id;
            $person = $people->get($otherId);
            $other = $person === null ? null : array_filter([
                'name' => ReviewerShortNames::shortName((string) $person->getAttribute('first_name'), (string) $person->getAttribute('last_name')),
                'customer_id' => $forStaff ? $person->getAttribute('public_id') : null,
            ], fn ($v) => $v !== null);
        }
        $details = $entry->getAttribute('details');
        $details = is_string($details) ? json_decode($details, true) : $details;

        return [
            'id' => (string) $entry->getAttribute('transaction_public_id'),
            /**
             * topup, payment, refund, sent, received, reversal or
             * adjustment: what the app's history shows.
             */
            'kind' => match ($type) {
                WalletTransaction::TOPUP => 'topup',
                WalletTransaction::ORDER_PAYMENT => 'payment',
                WalletTransaction::ORDER_REFUND => 'refund',
                WalletTransaction::TRANSFER => $amount < 0 ? 'sent' : 'received',
                WalletTransaction::TRANSFER_REVERSAL => 'reversal',
                default => 'adjustment',
            },
            'amount_centimes' => $amount,
            'balance_after_centimes' => (int) $entry->balance_after_centimes,
            'currency' => (string) $entry->currency,
            'order' => $order === null ? null : [
                'id' => $order->public_id,
                'reference' => $order->getAttribute('reference'),
                'restaurant_name' => $order->getAttribute('restaurant_name'),
            ],
            'transfer' => $transfer === null ? null : [
                'id' => $transfer->public_id,
                'note' => $transfer->getAttribute('note'),
                'other_person' => $other,
            ],
            // The reason finance gave for an adjustment is shown to the
            // customer too; staff also see who wrote it.
            'reason' => $type === WalletTransaction::ADJUSTMENT || $type === WalletTransaction::TRANSFER_REVERSAL || $forStaff ? $entry->getAttribute('reason') : null,
            'method' => is_array($details) ? ($details['method'] ?? $details['card'] ?? null) : null,
            'actor_user_id' => $forStaff ? $entry->getAttribute('actor_user_id') : null,
            'created_at' => $entry->created_at?->toIso8601String(),
        ];
    }
}
