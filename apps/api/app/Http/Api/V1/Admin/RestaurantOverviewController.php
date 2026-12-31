<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CityDirectory;
use App\Application\Restaurants\BranchSchedule;
use App\Application\Restaurants\RestaurantPayoutAccounts;
use App\Application\Settlements\Commission;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Support\Security\ContactMask;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One restaurant's overview, as the portal redesign draws it (Dec 2026):
 * the week against the week before, business details, branches with what
 * each is doing now, the menu, the people, what to watch, and its till.
 */
final class RestaurantOverviewController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly BranchSchedule $schedule,
        private readonly Commission $commission,
    ) {}

    public function __invoke(Request $request, string $restaurant): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $model = $this->inAdminCities(Restaurant::query(), 'city_id')->where('public_id', $restaurant)
            ->with(['branches' => fn ($b) => $b->with(['deliveryZone:id,name', 'hours']), 'members.user'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $tz = app(CityDirectory::class)->timezone($model->city_id === null ? null : (int) $model->city_id);
        $now = CarbonImmutable::now($tz);
        $week = $now->subDays(6)->startOfDay();
        $before = $week->subWeek();
        $branchIds = $model->branches->pluck('id');

        $range = fn (CarbonImmutable $from, CarbonImmutable $to) => DB::table('orders')->whereIn('branch_id', $branchIds)
            ->where('placed_at', '>=', $from->utc())->where('placed_at', '<', $to->utc())
            ->selectRaw("coalesce(sum(total_centimes) filter (where status <> 'cancelled'), 0) as sales, count(*) as n")
            ->selectRaw("count(*) filter (where status = 'cancelled') as cancelled")
            ->selectRaw('avg(extract(epoch from (accepted_at - placed_at))) filter (where accepted_at is not null) as accept_seconds')
            ->selectRaw('count(*) filter (where ready_at is not null and estimated_ready_at is not null) as timed')
            ->selectRaw('count(*) filter (where ready_at is not null and estimated_ready_at is not null and ready_at <= estimated_ready_at) as on_time')
            ->first();
        $thisWeek = $range($week, $now->addSecond());
        $lastWeek = $range($before, $week);
        $daily = DB::table('orders')->whereIn('branch_id', $branchIds)->where('placed_at', '>=', $week->utc())
            ->groupByRaw('1')->orderByRaw('1')
            ->selectRaw("date(placed_at at time zone ?) as d, count(*) as n, coalesce(sum(total_centimes) filter (where status <> 'cancelled'), 0) as sales, count(*) filter (where status = 'cancelled') as cancelled, count(*) filter (where ready_at is not null and estimated_ready_at is not null) as timed, count(*) filter (where ready_at is not null and estimated_ready_at is not null and ready_at <= estimated_ready_at) as on_time", [$tz])
            ->get()->keyBy('d');
        $days = collect(range(6, 0))->map(fn (int $back): string => $now->subDays($back)->toDateString());
        $pct = fn ($a, $b): ?float => (int) $b > 0 ? round(100 * (int) $a / (int) $b, 1) : null;

        $docs = DB::table('restaurant_documents')->where('restaurant_id', $model->id)->whereNull('file_removed_at')
            ->orderByDesc('id')->get(['type', 'reference', 'status', 'expires_on'])->unique('type')->keyBy('type');
        $contract = DB::table('restaurant_contract_acceptances')->join('restaurant_contracts', 'restaurant_contracts.id', '=', 'restaurant_contract_acceptances.restaurant_contract_id')
            ->where('restaurant_contract_acceptances.restaurant_id', $model->id)->orderByDesc('restaurant_contract_acceptances.accepted_at')
            ->first(['restaurant_contracts.version', 'restaurant_contract_acceptances.accepted_at']);
        $rule = $this->commission->ruleAt((int) $model->id, CarbonImmutable::now());
        $payout = app(RestaurantPayoutAccounts::class)->summary($model)['in_use'] ?? null;

        $paused = DB::table('branch_closures')->whereIn('branch_id', $branchIds)->where('kind', 'pause')->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->pluck('branch_id')->flip();
        $ordersToday = DB::table('orders')->whereIn('branch_id', $branchIds)->where('placed_at', '>=', $now->startOfDay()->utc())
            ->groupBy('branch_id')->selectRaw('branch_id, count(*) as n')->pluck('n', 'branch_id');
        $weekday = (int) $now->dayOfWeek;
        $branches = $model->branches->map(function (Branch $b) use ($paused, $ordersToday, $weekday): array {
            $open = $this->schedule->isOpen($b);
            $today = $b->hours->where('weekday', $weekday)->sortBy('opens_at')->values();

            return [
                'id' => (string) $b->public_id,
                'name' => (string) $b->name,
                'address' => $b->address,
                'now' => isset($paused[$b->id]) ? 'paused' : (! $open ? 'closed' : ($b->isBusy() ? 'busy' : 'open')),
                'busy_minutes' => $b->isBusy() ? (int) $b->getAttribute('busy_extra_minutes') : null,
                'hours_today' => $today->isEmpty() ? null : substr((string) $today->first()->opens_at, 0, 5).'–'.substr((string) $today->last()->closes_at, 0, 5),
                'zone' => $b->deliveryZone?->name,
                'orders_today' => (int) ($ordersToday[$b->id] ?? 0),
            ];
        })->values()->all();

        $items = DB::table('menu_items')->join('menu_categories', 'menu_categories.id', '=', 'menu_items.menu_category_id')
            ->where('menu_categories.restaurant_id', $model->id)->whereNull('menu_items.deleted_at')->whereNull('menu_categories.deleted_at');
        $soldOut = DB::table('branch_menu_items')->join('menu_items', 'menu_items.id', '=', 'branch_menu_items.menu_item_id')
            ->join('branches', 'branches.id', '=', 'branch_menu_items.branch_id')
            ->whereIn('branch_menu_items.branch_id', $branchIds)
            ->where(fn ($q) => $q->where('branch_menu_items.out_of_stock_until', '>', now())->orWhere('branch_menu_items.availability', 'out_of_stock_until_open'))
            ->limit(5)->get(['menu_items.name as item', 'branches.name as branch']);
        $lastChange = (clone $items)->max('menu_items.updated_at');

        $byRole = $model->members->groupBy('role');
        $owner = $byRole->get('owner')?->first()?->user;

        $watch = [];
        foreach ($docs as $type => $doc) {
            if ($doc->expires_on !== null && CarbonImmutable::parse($doc->expires_on)->lte($now->addDays(45))) {
                $watch[] = ['kind' => 'document_expiring', 'type' => $type, 'date' => (string) $doc->expires_on];
            } elseif ($doc->status === 'pending') {
                $watch[] = ['kind' => 'document_to_check', 'type' => $type];
            } elseif ($doc->status === 'rejected') {
                $watch[] = ['kind' => 'document_refused', 'type' => $type];
            }
        }
        if ($rule === null && $model->status->value === 'active') {
            $watch[] = ['kind' => 'no_commission'];
        }
        if ($contract === null) {
            $watch[] = ['kind' => 'no_contract'];
        }

        $pos = DB::table('pos_connections')->where('restaurant_id', $model->id)->whereNull('removed_at')->orderByDesc('id')->first(['public_id', 'status', 'environment', 'last_store_status']);

        $rating = (int) $model->rating_count > 0 ? (int) $model->rating_total / (int) $model->rating_count : null;
        $health = RestaurantsBoardController::health(
            RestaurantsBoardController::stats(collect([(int) $model->id]), $now->subDays(30)->utc())->get($model->id),
            $rating,
        );
        $rank = ['open' => 3, 'busy' => 2, 'paused' => 1, 'closed' => 0];
        $state = $model->status->value !== 'active' ? $model->status->value
            : collect($branches)->pluck('now')->sortByDesc(fn (string $s): int => $rank[$s] ?? 0)->first() ?? 'closed';

        return ApiResponse::data([
            'now' => $state,
            'health' => $health,
            'rating' => $rating === null ? null : round($rating, 1),
            'cuisine' => $model->cuisine,
            'zones' => collect($branches)->pluck('zone')->filter()->unique()->values()->all(),
            'owner_phone_masked' => ContactMask::phone($owner?->phone),
            'currency' => (string) ($model->currency ?? 'CDF'),
            'since' => $model->created_at?->toIso8601String(),
            'week' => [
                'sales_minor' => (int) $thisWeek->sales,
                'sales_before_minor' => (int) $lastWeek->sales,
                'orders' => (int) $thisWeek->n,
                'orders_before' => (int) $lastWeek->n,
                'accept_seconds' => $thisWeek->accept_seconds === null ? null : (int) round((float) $thisWeek->accept_seconds),
                'ready_on_time_percent' => $pct($thisWeek->on_time, $thisWeek->timed),
                'ready_on_time_before_percent' => $pct($lastWeek->on_time, $lastWeek->timed),
                'cancelled_percent' => $pct($thisWeek->cancelled, $thisWeek->n),
                'cancelled_before_percent' => $pct($lastWeek->cancelled, $lastWeek->n),
                'by_day' => $days->map(fn (string $d): array => [
                    'date' => $d,
                    'orders' => (int) ($daily[$d]->n ?? 0),
                    'sales_minor' => (int) ($daily[$d]->sales ?? 0),
                    'cancelled' => (int) ($daily[$d]->cancelled ?? 0),
                    'ready_on_time_percent' => isset($daily[$d]) ? $pct($daily[$d]->on_time, $daily[$d]->timed) : null,
                ])->values()->all(),
            ],
            'business' => [
                'rccm' => $docs->get('rccm')?->reference,
                'nif' => $docs->get('nif')?->reference,
                'contract' => $contract === null ? null : ['version' => (int) $contract->version, 'accepted_at' => CarbonImmutable::parse($contract->accepted_at)->toIso8601String()],
                'commission' => $rule === null ? null : ['percent' => round((int) $rule->getAttribute('percent_bps') / 100, 1), 'fixed_minor' => (int) $rule->getAttribute('fixed_minor')],
                'payout_account' => $payout === null ? null : ['label' => $payout['label'] ?? null, 'method' => $payout['method'] ?? null],
                'payout_weekday' => (int) config('settlements.weekday', 1),
            ],
            'branches' => $branches,
            'menu' => [
                'dishes' => (clone $items)->count(),
                'with_photos' => (clone $items)->where(fn ($q) => $q->whereNotNull('menu_items.image_path')->orWhereNotNull('menu_items.asset_key'))->count(),
                'sold_out' => $soldOut->map(fn ($s): array => ['item' => (string) $s->item, 'branch' => (string) $s->branch])->all(),
                'last_change_at' => $lastChange === null ? null : CarbonImmutable::parse($lastChange)->toIso8601String(),
            ],
            'people' => [
                'owner' => $owner?->name,
                'owner_email' => $owner?->email,
                'managers' => $byRole->get('manager')?->map(fn ($m) => $m->user?->name)->filter()->values()->all() ?? [],
                'staff' => $model->members->whereNotIn('role', ['owner', 'manager'])->count(),
            ],
            'watch' => $watch,
            'pos' => $pos === null ? null : ['id' => (string) $pos->public_id, 'status' => (string) $pos->status, 'environment' => (string) $pos->environment, 'store_status' => $pos->last_store_status],
        ]);
    }
}
