<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Domain\Payments\PaymentStatus;
use App\Models\DriverCashEntry;
use App\Models\Payment;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The finance overview for a period (close-out): money in, money out,
 * commission, what restaurants are owed and were paid, and the cash drivers
 * hold. Amounts are kept apart by currency and never added across
 * currencies.
 *
 * Where each figure comes from:
 *  - Money in, mobile money: payments that succeeded in the period (a
 *    payment later refunded still came in; the refund is under money out).
 *  - Money in, driver cash: cash drivers collected at the door in the
 *    period, and what they handed in to TastyLife.
 *  - Money out, refunds: payments given back in the period, and refunds
 *    still owed (whenever they arose).
 *  - Money out, payouts: statements marked paid in the period.
 *  - Commission: from statements made so far, for orders delivered in the
 *    period. Orders not yet on a statement count once their statement is
 *    made, so the latest days may read low until then.
 *  - Restaurant payouts due: statements issued and not yet paid.
 *  - Driver cash: what each driver holds now.
 */
final class FinanceOverview
{
    /** At most this many drivers listed with cash in hand; the rest are in the totals. */
    public const MAX_DRIVERS = 200;

    /** @return array<string, mixed> */
    public function for(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $mobileMoney = Payment::query()
            ->where('purpose', Payment::FOR_ORDER)
            ->whereIn('status', [PaymentStatus::Succeeded->value, PaymentStatus::Refunded->value])
            ->whereBetween('succeeded_at', [$from, $to])
            ->groupBy('currency', 'provider')->orderBy('currency')->orderBy('provider')
            ->selectRaw('currency, provider, count(*) as n, sum(amount_centimes) as amount')
            ->get()
            ->map(fn ($r): array => ['currency' => (string) $r->currency, 'provider' => (string) $r->provider, 'count' => (int) $r->n, 'amount_minor' => (int) $r->amount])
            ->values()->all();

        $cash = DriverCashEntry::query()
            ->whereBetween('occurred_at', [$from, $to])
            ->whereIn('kind', ['collected', 'handed_in'])
            ->groupBy('currency', 'kind')->orderBy('currency')
            ->selectRaw('currency, kind, count(*) as n, sum(amount_minor) as amount')
            ->get();

        $refunded = Payment::query()->whereBetween('refunded_at', [$from, $to])
            ->groupBy('currency')->orderBy('currency')
            ->selectRaw('currency, count(*) as n, sum(amount_centimes) as amount')->get();
        $owed = Payment::query()->whereNotNull('refund_required_at')->whereNull('refunded_at')
            ->groupBy('currency')->orderBy('currency')
            ->selectRaw('currency, count(*) as n, sum(amount_centimes) as amount')->get();

        $paid = SettlementStatement::query()->where('status', 'paid')->whereBetween('paid_at', [$from, $to])
            ->groupBy('party_type', 'currency')->orderBy('party_type')->orderBy('currency')
            ->selectRaw('party_type, currency, count(*) as n, sum(net_minor) as amount')->get();

        $commission = SettlementLine::query()
            ->join('settlement_statements', 'settlement_statements.id', '=', 'settlement_lines.settlement_statement_id')
            ->where('settlement_lines.kind', 'order')
            ->whereBetween('settlement_lines.occurred_at', [$from, $to])
            ->groupBy('settlement_statements.currency')->orderBy('settlement_statements.currency')
            ->selectRaw('settlement_statements.currency as currency, count(*) as n, sum(settlement_lines.gross_minor) as gross, sum(settlement_lines.commission_minor) as commission')
            ->get();

        $due = SettlementStatement::query()->where('party_type', 'restaurant')->where('status', 'issued')->where('net_minor', '>', 0)
            ->groupBy('currency')->orderBy('currency')
            ->selectRaw('currency, count(*) as n, sum(net_minor) as amount')->get();

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'money_in' => [
                'mobile_money' => $mobileMoney,
                'driver_cash_collected' => $this->rows($cash->where('kind', 'collected')),
                // Stored as negative entries (they lower what the driver holds); shown as amounts received.
                'driver_cash_handed_in' => $this->rows($cash->where('kind', 'handed_in'), negate: true),
            ],
            'money_out' => [
                'refunds' => $this->rows($refunded),
                'refunds_owed' => $this->rows($owed),
                'restaurant_payouts' => $this->rows($paid->where('party_type', 'restaurant')),
                'driver_payouts' => $this->rows($paid->where('party_type', 'driver')),
            ],
            'commission' => $commission->map(fn ($r): array => [
                'currency' => (string) $r->currency,
                'orders' => (int) $r->n,
                'food_sales_minor' => (int) $r->gross,
                'commission_minor' => (int) $r->commission,
            ])->values()->all(),
            'restaurant_payouts_due' => $this->rows($due),
            'driver_cash' => $this->driverCash(),
        ];
    }

    /**
     * The overview as spreadsheet rows: section, item, currency, count, amount.
     *
     * @param  array<string, mixed>  $overview
     * @return list<list<string|int>>
     */
    public static function csvRows(array $overview): array
    {
        $rows = [['section', 'item', 'currency', 'count', 'amount_minor']];

        foreach ($overview['money_in']['mobile_money'] as $r) {
            $rows[] = ['money_in', 'mobile_money:'.$r['provider'], $r['currency'], $r['count'], $r['amount_minor']];
        }
        foreach (['driver_cash_collected', 'driver_cash_handed_in'] as $item) {
            foreach ($overview['money_in'][$item] as $r) {
                $rows[] = ['money_in', $item, $r['currency'], $r['count'], $r['amount_minor']];
            }
        }
        foreach ($overview['money_out'] as $item => $list) {
            foreach ($list as $r) {
                $rows[] = ['money_out', $item, $r['currency'], $r['count'], $r['amount_minor']];
            }
        }
        foreach ($overview['commission'] as $r) {
            $rows[] = ['commission', 'food_sales', $r['currency'], $r['orders'], $r['food_sales_minor']];
            $rows[] = ['commission', 'commission', $r['currency'], $r['orders'], $r['commission_minor']];
        }
        foreach ($overview['restaurant_payouts_due'] as $r) {
            $rows[] = ['restaurant_payouts_due', 'statements_not_paid', $r['currency'], $r['count'], $r['amount_minor']];
        }
        foreach ($overview['driver_cash']['drivers'] as $d) {
            $rows[] = ['driver_cash_held', (string) $d['name'], $d['currency'], 1, $d['held_minor']];
        }

        return $rows;
    }

    /**
     * @param  iterable<object>  $rows
     * @return list<array{currency: string, count: int, amount_minor: int}>
     */
    private function rows(iterable $rows, bool $negate = false): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['currency' => (string) $r->currency, 'count' => (int) $r->n, 'amount_minor' => ($negate ? -1 : 1) * (int) $r->amount];
        }

        return $out;
    }

    /** @return array{totals: list<array{currency: string, drivers: int, held_minor: int}>, drivers: list<array<string, mixed>>, truncated: bool} */
    private function driverCash(): array
    {
        $held = DriverCashEntry::query()
            ->groupBy('driver_id', 'currency')
            ->havingRaw('sum(amount_minor) <> 0')
            ->selectRaw('driver_id, currency, sum(amount_minor) as held, max(occurred_at) filter (where kind = \'handed_in\') as last_hand_in')
            ->orderByRaw('sum(amount_minor) desc')
            ->get();

        $totals = $held->groupBy('currency')->map(fn ($group, $currency): array => [
            'currency' => (string) $currency,
            'drivers' => $group->count(),
            'held_minor' => (int) $group->sum('held'),
        ])->sortKeys()->values()->all();

        $top = $held->take(self::MAX_DRIVERS);
        $entries = DriverCashEntry::query()->whereIn('driver_id', $top->pluck('driver_id')->unique())
            ->select(DB::raw('distinct on (driver_id) driver_id, id'))->orderBy('driver_id')->orderBy('id')
            ->with('driver.user:id,name')->get()->keyBy('driver_id');

        return [
            'totals' => $totals,
            'drivers' => $top->map(function ($r) use ($entries): array {
                $driver = $entries->get($r->driver_id)?->getRelationValue('driver');

                return [
                    'driver_id' => $driver?->public_id,
                    'name' => $driver?->getRelationValue('user')?->getAttribute('name'),
                    'currency' => (string) $r->currency,
                    'held_minor' => (int) $r->held,
                    'last_hand_in_at' => $r->last_hand_in === null ? null : CarbonImmutable::parse((string) $r->last_hand_in)->toIso8601String(),
                ];
            })->values()->all(),
            'truncated' => $held->count() > self::MAX_DRIVERS,
        ];
    }
}
