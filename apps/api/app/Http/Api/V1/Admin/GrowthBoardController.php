<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Growth and offers as the portal redesign draws it (Dec 2026):
 *
 *  - today: the share of orders with a promo, what promos cost, new
 *    customers (first order today), and how many of last month's new
 *    customers came back within 30 days of their first order;
 *  - promo codes, live, scheduled or ended, with uses, sales and who pays;
 *  - restaurant offers waiting for approval;
 *  - the home banners, in order;
 *  - the last messages to customers, with how many opened them and how
 *    many ordered within a day.
 */
final class GrowthBoardController extends Controller
{
    use RequiresPermission;

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $f = $request->validate(['codes' => ['nullable', 'in:live,scheduled,ended']]);
        $tz = (string) config('settlements.timezone', 'Africa/Kinshasa');
        $now = CarbonImmutable::now($tz);
        $today = $now->startOfDay()->utc();

        $promo = 'coalesce(code_discount_centimes, 0) + coalesce(offer_discount_centimes, 0) + coalesce(voucher_discount_centimes, 0) + coalesce(plus_discount_centimes, 0)';
        $day = fn (CarbonImmutable $from, CarbonImmutable $to) => DB::table('orders')->where('status', '<>', 'cancelled')
            ->where('placed_at', '>=', $from)->where('placed_at', '<', $to)
            ->selectRaw("count(*) as n, count(*) filter (where ($promo) > 0) as with_promo, coalesce(sum($promo), 0) as cost, coalesce(sum(total_centimes), 0) as sales")->first();
        $byDay = collect(range(6, 0))->map(function (int $back) use ($now, $day): array {
            $from = $now->subDays($back)->startOfDay()->utc();
            $r = $day($from, $from->addDay());

            return ['n' => (int) $r->n, 'with_promo' => (int) $r->with_promo, 'cost' => (int) $r->cost, 'sales' => (int) $r->sales];
        });
        $t = $byDay->last();

        $firsts = DB::table('orders')->where('status', '<>', 'cancelled')->groupBy('customer_id')->selectRaw('customer_id, min(placed_at) as first_at');
        $newByDay = collect(range(6, 0))->map(fn (int $back) => DB::query()->fromSub($firsts, 'f')
            ->where('first_at', '>=', $now->subDays($back)->startOfDay()->utc())->where('first_at', '<', $now->subDays($back - 1)->startOfDay()->utc())->count());

        // Last month's new customers: did they order again within 30 days of the first order?
        $cohort = DB::query()->fromSub($firsts, 'f')->where('first_at', '>=', $now->subDays(60)->utc())->where('first_at', '<', $now->subDays(30)->utc());
        $cohortSize = (clone $cohort)->count();
        $cameBack = (clone $cohort)->whereExists(fn ($q) => $q->from('orders as o2')->whereColumn('o2.customer_id', 'f.customer_id')
            ->where('o2.status', '<>', 'cancelled')->whereColumn('o2.placed_at', '>', 'f.first_at')
            ->whereRaw("o2.placed_at <= f.first_at + interval '30 days'"))->count();

        $codes = DB::table('discount_codes as c')->leftJoin('restaurants as r', 'r.id', '=', 'c.restaurant_id')
            ->whereNull('c.customer_id')->whereNull('c.voucher_batch_id');
        $state = fn ($q, string $s) => match ($s) {
            'scheduled' => $q->where('c.active', true)->where('c.starts_at', '>', now()),
            'ended' => $q->where(fn ($w) => $w->where('c.active', false)->orWhere('c.ends_at', '<=', now())
                ->orWhereRaw('c.max_uses_total is not null and c.uses_count >= c.max_uses_total')),
            default => $q->where('c.active', true)->where(fn ($w) => $w->whereNull('c.starts_at')->orWhere('c.starts_at', '<=', now()))
                ->where(fn ($w) => $w->whereNull('c.ends_at')->orWhere('c.ends_at', '>', now()))
                ->whereRaw('(c.max_uses_total is null or c.uses_count < c.max_uses_total)'),
        };
        $which = $f['codes'] ?? 'live';
        $rows = $state(clone $codes, $which)->orderByDesc('c.id')->limit(20)
            ->get(['c.id', 'c.public_id', 'c.code', 'c.kind', 'c.percent_bps', 'c.amount_minor', 'c.max_discount_minor', 'c.min_subtotal_minor', 'c.first_order_only',
                'c.starts_at', 'c.ends_at', 'c.funded_by', 'c.restaurant_share_bps', 'c.uses_count', 'r.name as restaurant']);
        $sales = DB::table('discount_redemptions as d')->join('orders as o', 'o.id', '=', 'd.order_id')->whereIn('d.discount_code_id', $rows->pluck('id'))
            ->where('o.status', '<>', 'cancelled')->groupBy('d.discount_code_id')->selectRaw('d.discount_code_id, sum(o.total_centimes) as s')->pluck('s', 'discount_code_id');

        $campaigns = DB::table('marketing_campaigns')->whereNotNull('launched_at')->orderByDesc('launched_at')->limit(3)
            ->get(['id', 'public_id', 'name', 'launched_at', 'recurrence', 'status']);
        $messages = $campaigns->map(function ($c): array {
            $sent = DB::table('marketing_messages')->where('campaign_id', $c->id)->where('is_test', false)->whereNotNull('sent_at');
            $people = (clone $sent)->count();
            $opened = (clone $sent)->whereNotNull('opened_at')->count();
            $ordered = (clone $sent)->whereExists(fn ($q) => $q->from('orders')->whereColumn('orders.customer_id', 'marketing_messages.customer_id')
                ->where('orders.status', '<>', 'cancelled')->whereColumn('orders.placed_at', '>=', 'marketing_messages.sent_at')
                ->whereRaw("orders.placed_at < marketing_messages.sent_at + interval '1 day'"))->count();

            return [
                'id' => (string) $c->public_id,
                'name' => (string) $c->name,
                'sent_at' => CarbonImmutable::parse($c->launched_at)->toIso8601String(),
                'recurring' => $c->recurrence !== null,
                'people' => $people,
                'opened_percent' => $people === 0 ? null : round(100 * $opened / $people, 1),
                'ordered_percent' => $people === 0 ? null : round(100 * $ordered / $people, 1),
            ];
        });

        $pct = fn (int $a, int $b): ?float => $b > 0 ? round(100 * $a / $b, 1) : null;

        return ApiResponse::data([
            'currency' => 'CDF',
            'today' => [
                'promo_share_percent' => $pct($t['with_promo'], $t['n']),
                'promo_cost_minor' => $t['cost'],
                'promo_cost_share_percent' => $pct($t['cost'], $t['sales']),
                'new_customers' => (int) $newByDay->last(),
                'came_back_percent' => $pct($cameBack, $cohortSize),
                'came_back_of' => $cohortSize,
            ],
            'lines' => [
                'promo_share' => $byDay->map(fn (array $d) => $d['n'] > 0 ? round(100 * $d['with_promo'] / $d['n'], 1) : 0)->values()->all(),
                'promo_cost' => $byDay->pluck('cost')->values()->all(),
                'new_customers' => $newByDay->values()->all(),
            ],
            'codes_view' => $which,
            'code_counts' => collect(['live', 'scheduled', 'ended'])->mapWithKeys(fn (string $s) => [$s => $state(clone $codes, $s)->count()])->all(),
            'codes' => $rows->map(fn ($c): array => [
                'id' => (string) $c->public_id,
                'code' => (string) $c->code,
                'kind' => (string) $c->kind,
                'percent' => $c->percent_bps === null ? null : round((int) $c->percent_bps / 100, 1),
                'amount_minor' => $c->amount_minor === null ? null : (int) $c->amount_minor,
                'max_discount_minor' => $c->max_discount_minor === null ? null : (int) $c->max_discount_minor,
                'min_subtotal_minor' => $c->min_subtotal_minor === null ? null : (int) $c->min_subtotal_minor,
                'first_order_only' => (bool) $c->first_order_only,
                'restaurant' => $c->restaurant,
                'starts_at' => $c->starts_at === null ? null : CarbonImmutable::parse($c->starts_at)->toIso8601String(),
                'ends_at' => $c->ends_at === null ? null : CarbonImmutable::parse($c->ends_at)->toIso8601String(),
                'funded_by' => (string) $c->funded_by,
                'restaurant_share_percent' => $c->restaurant_share_bps === null ? null : (int) round((int) $c->restaurant_share_bps / 100),
                'uses' => (int) $c->uses_count,
                'sales_minor' => (int) ($sales[$c->id] ?? 0),
            ])->values()->all(),
            'offers_to_approve' => DB::table('offers')->where('review_status', 'pending')->count(),
            'banners' => DB::table('ad_banners')->where('active', true)->where('placement', 'home_carousel')
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->orderBy('position')->limit(3)->get(['public_id', 'title', 'target_promo_code', 'starts_at', 'ends_at', 'position'])
                ->map(fn ($b): array => [
                    'id' => (string) $b->public_id,
                    'title' => (string) $b->title,
                    'code' => $b->target_promo_code,
                    'live' => $b->starts_at === null || CarbonImmutable::parse($b->starts_at)->lte(now()),
                    'ends_at' => $b->ends_at === null ? null : CarbonImmutable::parse($b->ends_at)->toIso8601String(),
                    'position' => (int) $b->position,
                ])->values()->all(),
            'messages' => $messages->values()->all(),
        ]);
    }
}
