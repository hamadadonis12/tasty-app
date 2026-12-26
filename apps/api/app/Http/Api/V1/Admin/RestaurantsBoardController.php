<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CityDirectory;
use App\Application\Restaurants\BranchSchedule;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Restaurants as the portal redesign draws the list (Dec 2026): where new
 * ones stand on the way to going live, what each is doing now (open, busy,
 * paused, offline in rush hour, closed), a health score over 30 days, the
 * rating, today's sales and the share cancelled.
 *
 * The health score mixes four things over 30 days, each worth a quarter:
 * orders accepted within 3 minutes, orders ready by the time the kitchen
 * gave, orders not cancelled, and the rating. A part with no data yet is
 * left out and the others count for more.
 */
final class RestaurantsBoardController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    /** Lunch and dinner, on the city's clock: a pause then is "offline in rush hour". */
    private const RUSH = [[11 * 60 + 30, 14 * 60], [18 * 60, 21 * 60 + 30]];

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $f = $request->validate([
            'view' => ['nullable', 'in:open,busy,offline_rush,paused'],
            'zone' => ['nullable', 'uuid'],
            'cuisine' => ['nullable', 'uuid'],
            'health' => ['nullable', 'in:good,watch,poor'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
        $tz = app(CityDirectory::class)->timezone(null);
        $now = CarbonImmutable::now($tz);
        $since = $now->subDays(30)->utc();
        $today = $now->startOfDay()->utc();

        $restaurants = $this->inAdminCities(Restaurant::query(), 'city_id')
            ->when(isset($f['search']) && trim((string) $f['search']) !== '', fn ($q) => $q->where('name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $f['search'])).'%'))
            ->when(isset($f['cuisine']), fn ($q) => $q->whereIn('id', DB::table('restaurant_cuisines')->join('cuisines', 'cuisines.id', '=', 'restaurant_cuisines.cuisine_id')
                ->where('cuisines.public_id', $f['cuisine'])->select('restaurant_cuisines.restaurant_id')))
            ->when(isset($f['zone']), fn ($q) => $q->whereIn('id', Branch::query()->whereIn('delivery_zone_id', DB::table('delivery_zones')->where('public_id', $f['zone'])->select('id'))->select('restaurant_id')))
            ->with(['branches' => fn ($b) => $b->with('deliveryZone:id,name')])
            ->orderBy('name')->limit(500)->get();
        $ids = $restaurants->pluck('id');

        $stats = self::stats($ids, $since);
        $sales = DB::table('orders')->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->whereIn('branches.restaurant_id', $ids)->where('orders.placed_at', '>=', $today)->where('orders.status', '<>', 'cancelled')
            ->groupBy('branches.restaurant_id')->selectRaw('branches.restaurant_id as r, sum(orders.total_centimes) as s')->pluck('s', 'r');
        $paused = DB::table('branch_closures')->where('kind', 'pause')->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->pluck('branch_id')->flip();

        $minutes = $now->hour * 60 + $now->minute;
        $inRush = collect(self::RUSH)->contains(fn (array $w): bool => $minutes >= $w[0] && $minutes < $w[1]);
        $schedule = app(BranchSchedule::class);

        $rows = $restaurants->map(function (Restaurant $r) use ($stats, $sales, $paused, $inRush, $schedule): array {
            $s = $stats->get($r->id);
            $state = 'closed';
            $busyMinutes = null;
            if ($r->status->value !== 'active') {
                $state = $r->status->value;
            } else {
                $rank = ['open' => 4, 'busy' => 3, 'offline_rush' => 2, 'paused' => 1, 'closed' => 0];
                foreach ($r->branches as $b) {
                    $open = $schedule->isOpen($b);
                    $branchState = isset($paused[$b->id]) ? ($open && $inRush ? 'offline_rush' : 'paused')
                        : (! $open ? 'closed' : ($b->isBusy() ? 'busy' : 'open'));
                    if ($rank[$branchState] > $rank[$state]) {
                        $state = $branchState;
                        $busyMinutes = $branchState === 'busy' ? (int) $b->getAttribute('busy_extra_minutes') : null;
                    }
                }
            }

            $rating = (int) $r->rating_count > 0 ? (int) $r->rating_total / (int) $r->rating_count : null;
            $zone = $r->branches->first()?->deliveryZone?->name;

            return [
                'id' => (string) $r->public_id,
                'name' => (string) $r->name,
                'zone' => $zone,
                'branches' => $r->branches->count(),
                'status' => $r->status->value,
                'now' => $state,
                'busy_minutes' => $busyMinutes,
                'health' => self::health($s, $rating),
                'rating' => $rating === null ? null : round($rating, 1),
                'sales_today_minor' => (int) ($sales[$r->id] ?? 0),
                'cancelled_percent' => $s === null || (int) $s->n === 0 ? null : round(100 * (int) $s->cancelled / (int) $s->n, 1),
                'currency' => (string) ($r->currency ?? 'CDF'),
                // The restaurant's own number for customers (not a person's): shown in full.
                'phone' => $r->branches->first()?->getAttribute('public_phone') ?? $r->branches->first()?->getAttribute('contact_phone'),
            ];
        });

        $counts = ['all' => $rows->count()] + collect(['open', 'busy', 'offline_rush', 'paused'])
            ->mapWithKeys(fn (string $v): array => [$v => $rows->where('now', $v)->count()])->all();
        $health = $f['health'] ?? null;
        $shown = $rows
            ->when(isset($f['view']), fn ($c) => $c->where('now', $f['view']))
            ->when($health !== null, fn ($c) => $c->filter(fn (array $r): bool => $r['health'] !== null && match ($health) {
                'good' => $r['health'] >= 90, 'watch' => $r['health'] >= 80 && $r['health'] < 90, default => $r['health'] < 80,
            }))
            ->values()->all();

        $pending = fn () => $this->inAdminCities(Restaurant::query(), 'city_id')->where('status', 'pending');

        return ApiResponse::data([
            'pipeline' => [
                'applications' => DB::table('restaurant_applications')->where('status', 'submitted')->count(),
                'documents' => DB::table('restaurant_documents')->where('status', 'pending')->distinct()->count('restaurant_id'),
                'menu' => $pending()->whereNotExists(fn ($q) => $q->from('menu_categories')->join('menu_items', 'menu_items.menu_category_id', '=', 'menu_categories.id')
                    ->whereColumn('menu_categories.restaurant_id', 'restaurants.id')->whereNull('menu_items.deleted_at'))->count(),
                'ready' => $pending()->whereNotNull('setup_submitted_at')->count(),
            ],
            'counts' => $counts,
            'rows' => $shown,
            'zones' => DB::table('delivery_zones')->where('active', true)->orderBy('name')->get(['public_id as id', 'name']),
            // The restaurant portal's sign-up page, to send to a restaurant (Invite restaurant).
            'apply_url' => rtrim((string) config('app.owner_portal_url'), '/').'/apply',
            'cuisines' => DB::table('cuisines')->where('active', true)->orderBy('position')->get(['public_id as id', 'name_en', 'name_fr']),
        ]);
    }

    /**
     * Order figures per restaurant since a moment: count, cancelled, accepted
     * (and within 3 minutes), timed and ready on time.
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, object>
     */
    public static function stats(Collection $ids, \DateTimeInterface $since): Collection
    {
        return DB::table('orders')->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->whereIn('branches.restaurant_id', $ids)->where('orders.placed_at', '>=', $since)
            ->groupBy('branches.restaurant_id')
            ->selectRaw('branches.restaurant_id as r, count(*) as n')
            ->selectRaw("count(*) filter (where orders.status = 'cancelled') as cancelled")
            ->selectRaw('count(*) filter (where orders.accepted_at is not null) as accepted')
            ->selectRaw("count(*) filter (where orders.accepted_at is not null and orders.accepted_at <= orders.placed_at + interval '3 minutes') as quick")
            ->selectRaw('count(*) filter (where orders.ready_at is not null and orders.estimated_ready_at is not null) as timed')
            ->selectRaw('count(*) filter (where orders.ready_at is not null and orders.estimated_ready_at is not null and orders.ready_at <= orders.estimated_ready_at) as ready_on_time')
            ->get()->keyBy('r');
    }

    /** The health score (see the class note); null while there is nothing to score. */
    public static function health(?object $s, ?float $rating): ?int
    {
        $parts = [];
        if ($s !== null && (int) $s->accepted > 0) {
            $parts[] = (int) $s->quick / (int) $s->accepted;
        }
        if ($s !== null && (int) $s->timed > 0) {
            $parts[] = (int) $s->ready_on_time / (int) $s->timed;
        }
        if ($s !== null && (int) $s->n > 0) {
            $parts[] = 1 - min(1, 10 * (int) $s->cancelled / (int) $s->n);
        }
        if ($rating !== null) {
            $parts[] = $rating / 5;
        }

        return $parts === [] ? null : (int) round(100 * array_sum($parts) / count($parts));
    }
}
