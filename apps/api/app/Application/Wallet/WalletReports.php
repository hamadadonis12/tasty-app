<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use App\Models\WalletTransfer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The wallet's totals for finance: how much customer money TastyLife holds
 * (the platform's liability, which a licensed partner must cover in full),
 * and what came in and went out over a period.
 */
final class WalletReports
{
    /** @return array<string, mixed> */
    public function totals(Carbon $from, Carbon $to): array
    {
        $held = WalletAccount::query()->where('kind', WalletAccount::CUSTOMER)
            ->groupBy('currency')
            ->select('currency', DB::raw('sum(balance_centimes) as total'), DB::raw('count(*) filter (where balance_centimes > 0) as holders'))
            ->get()
            ->map(fn ($row): array => [
                'currency' => (string) $row->getAttribute('currency'),
                'customer_money_held_centimes' => (int) $row->getAttribute('total'),
                'customers_with_money' => (int) $row->getAttribute('holders'),
            ])->values()->all();

        $platform = WalletAccount::query()->where('kind', WalletAccount::PLATFORM)->get(['code', 'currency', 'balance_centimes'])
            ->map(fn (WalletAccount $a): array => ['account' => (string) $a->code, 'currency' => $a->currency, 'balance_centimes' => (int) $a->balance_centimes])
            ->values()->all();

        $flows = WalletTransaction::query()->whereBetween('created_at', [$from, $to])
            ->groupBy('type', 'currency')
            ->select('type', 'currency', DB::raw('count(*) as count'), DB::raw('sum(amount_centimes) as total'))
            ->get()
            ->map(fn ($row): array => [
                'type' => (string) $row->getAttribute('type'),
                'currency' => (string) $row->getAttribute('currency'),
                'count' => (int) $row->getAttribute('count'),
                'total_centimes' => (int) $row->getAttribute('total'),
            ])->values()->all();

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'held' => $held,
            'platform_accounts' => $platform,
            'flows' => $flows,
            'transfers_reversed' => WalletTransfer::query()->whereBetween('reversed_at', [$from, $to])->count(),
            // Empty when every balance equals its entries and every movement
            // adds up to zero.
            'ledger_problems' => app(WalletLedger::class)->check(),
        ];
    }

    /** Whether any customer holds money: the currency may not change then. */
    public function moneyHeld(): bool
    {
        return WalletAccount::query()->where('kind', WalletAccount::CUSTOMER)->where('balance_centimes', '>', 0)->exists();
    }
}
