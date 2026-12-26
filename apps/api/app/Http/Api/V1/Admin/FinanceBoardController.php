<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Finance and payouts as the portal redesign draws it (Dec 2026), for this
 * week, this month or chosen days, against the period before:
 *
 *  - money in: delivered orders, whatever the payment;
 *  - TastyLife revenue: the commission on them, by the rule in force when
 *    each was placed (Commission::forOrder, in SQL; fixed fees are taken
 *    as written, in francs);
 *  - to pay out: statements issued and not yet paid, by who receives them;
 *  - cash still with drivers, and who has held it longest;
 *  - sales against what is owed to partners, day by day;
 *  - payment providers today.
 *
 * Platform-wide figures, like the finance overview (tracker B1).
 */
final class FinanceBoardController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    /** Cash held longer than this is flagged. */
    public const CASH_HOURS = 24;

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $this->refuseWhenLimitedToCities();
        $f = $request->validate([
            'period' => ['nullable', 'in:week,month,custom'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $tz = (string) config('settlements.timezone', 'Africa/Kinshasa');
        $now = CarbonImmutable::now($tz);
        $period = $f['period'] ?? 'week';
        [$from, $to] = match ($period) {
            'month' => [$now->startOfMonth(), $now],
            'custom' => [
                isset($f['from']) ? CarbonImmutable::parse($f['from'], $tz)->startOfDay() : $now->subDays(6)->startOfDay(),
                isset($f['to']) ? CarbonImmutable::parse($f['to'], $tz)->endOfDay() : $now,
            ],
            default => [$now->subDays(6)->startOfDay(), $now],
        };
        if ($from->greaterThan($to) || $from->diffInDays($to) > 92) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['from' => [__('Choose a period of at most three months, starting before it ends.')]]);
        }
        $length = $from->diffInSeconds($to);
        $beforeFrom = $from->subSeconds((int) $length);

        $figures = fn (CarbonImmutable $a, CarbonImmutable $b) => $this->sales($a, $b)
            ->selectRaw('coalesce(sum(o.total_centimes), 0) as sales, coalesce(sum(cr.commission), 0) as commission, count(*) as orders')->first();
        $now_ = $figures($from, $to);
        $before = $figures($beforeFrom, $from);
        $days = $this->sales($from, $to)->groupByRaw('1')->orderByRaw('1')
            ->selectRaw('date(o.placed_at at time zone ?) as d, sum(o.total_centimes) as sales, sum(cr.commission) as commission', [$tz])
            ->get()->keyBy('d');
        $byDay = [];
        for ($d = $from->startOfDay(); $d->lte($to); $d = $d->addDay()) {
            $row = $days->get($d->toDateString());
            $sales = (int) ($row->sales ?? 0);
            $byDay[] = ['date' => $d->toDateString(), 'sales_minor' => $sales, 'owed_minor' => $sales - (int) ($row->commission ?? 0)];
        }

        // Drivers managed by a delivery company are shown as that company's run.
        $payouts = DB::table('settlement_statements as s')->leftJoin('drivers as d', 'd.id', '=', 's.driver_id')
            ->where('s.status', 'issued')->where('s.net_minor', '>', 0)
            ->groupByRaw('1')->selectRaw("case when s.party_type = 'driver' and d.fleet_partner_id is not null then 'fleet' else s.party_type end as party, count(*) as n, sum(s.net_minor) as amount, count(distinct d.fleet_partner_id) as companies")
            ->get()->keyBy('party');
        $refundCharges = DB::table('settlement_adjustments')->where('party_type', 'restaurant')->where('amount_minor', '<', 0)
            ->whereNotNull('order_id')->where('created_at', '>=', $from->utc())
            ->selectRaw('count(*) as n, coalesce(sum(-amount_minor), 0) as amount')->first();
        $weekday = max(1, min(7, (int) config('settlements.weekday', 1)));
        $nextRun = $now->addDays(($weekday - $now->isoWeekday() + 7) % 7 ?: 7)->startOfDay();

        // Cash each driver holds, and since when: the oldest collection after their last hand-in.
        $cash = DB::table('driver_cash_entries as e')
            ->groupBy('e.driver_id')->havingRaw('sum(e.amount_minor) > 0')
            ->selectRaw('e.driver_id, sum(e.amount_minor) as held')
            ->selectRaw("min(e.occurred_at) filter (where e.kind = 'collected' and e.occurred_at > coalesce((select max(h.occurred_at) from driver_cash_entries h where h.driver_id = e.driver_id and h.kind = 'handed_in'), '-infinity'::timestamp)) as since")
            ->get();
        $names = DB::table('drivers')->join('users', 'users.id', '=', 'drivers.user_id')->whereIn('drivers.id', $cash->pluck('driver_id'))
            ->pluck('users.name', 'drivers.id');
        $publicIds = DB::table('drivers')->whereIn('id', $cash->pluck('driver_id'))->pluck('public_id', 'id');
        $old = $cash->filter(fn ($c) => $c->since !== null && CarbonImmutable::parse($c->since)->lt(now()->subHours(self::CASH_HOURS)));

        $today = $now->startOfDay()->utc();
        $providers = DB::table('payments')->where('created_at', '>=', $today)->where('purpose', '<>', 'plus')
            ->groupBy('method')->selectRaw("method, count(*) as n, coalesce(sum(amount_centimes) filter (where status = 'succeeded'), 0) as amount, count(*) filter (where status = 'failed') as failed")
            ->get();
        $cashToday = (int) DB::table('orders')->where('payment_method', 'cash')->where('status', 'delivered')->where('placed_at', '>=', $today)->sum('total_centimes');

        return ApiResponse::data([
            'period' => $period,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'currency' => 'CDF',
            'money_in_minor' => (int) $now_->sales,
            'money_in_before_minor' => (int) $before->sales,
            'revenue_minor' => (int) $now_->commission,
            'revenue_before_minor' => (int) $before->commission,
            'orders' => (int) $now_->orders,
            'by_day' => $byDay,
            'to_pay_minor' => (int) $payouts->sum(fn ($p) => (int) $p->amount),
            'to_pay_count' => (int) $payouts->sum(fn ($p) => (int) $p->n),
            'next_statements_on' => $nextRun->toDateString(),
            'payout_runs' => collect(['restaurant', 'fleet', 'driver'])->map(fn (string $party): array => [
                'party' => $party,
                'statements' => (int) ($payouts[$party]->n ?? 0),
                'amount_minor' => (int) ($payouts[$party]->amount ?? 0),
                'companies' => $party === 'fleet' ? (int) ($payouts[$party]->companies ?? 0) : null,
            ])->values()->all(),
            'refund_charges' => ['count' => (int) $refundCharges->n, 'amount_minor' => (int) $refundCharges->amount],
            'cash' => [
                'held_minor' => (int) $cash->sum('held'),
                'drivers' => $cash->count(),
                'over_hours' => $old->count(),
                'hours' => self::CASH_HOURS,
                'longest' => $cash->sortBy(fn ($c) => $c->since ?? '9999')->take(6)->map(fn ($c): array => [
                    'driver_id' => $publicIds[$c->driver_id] ?? null,
                    'name' => $names[$c->driver_id] ?? null,
                    'held_minor' => (int) $c->held,
                    'since' => $c->since === null ? null : CarbonImmutable::parse($c->since)->toIso8601String(),
                ])->values()->all(),
            ],
            'providers' => $providers->map(fn ($p): array => [
                'method' => (string) $p->method,
                'payments' => (int) $p->n,
                'amount_minor' => (int) $p->amount,
                'state' => (int) $p->n >= 5 && (int) $p->failed / (int) $p->n > 0.2 ? 'failing' : ((int) $p->failed > 0 ? 'some_failures' : 'working'),
            ])->values()->all(),
            'cash_today_minor' => $cashToday,
        ]);
    }

    /** Delivered orders placed in the period, each with its commission. */
    private function sales(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('orders as o')->join('branches as b', 'b.id', '=', 'o.branch_id')
            ->leftJoin(DB::raw('lateral (select least(o.subtotal_centimes, (o.subtotal_centimes * r.percent_bps + 5000) / 10000 + r.fixed_minor) as commission
                from commission_rules r where r.restaurant_id = b.restaurant_id and r.effective_from <= o.placed_at
                and (r.effective_to is null or r.effective_to > o.placed_at) order by r.effective_from desc limit 1) as cr'), DB::raw('true'), '=', DB::raw('true'))
            ->where('o.status', 'delivered')
            ->where('o.placed_at', '>=', $from->utc())->where('o.placed_at', '<', $to->utc());
    }
}
