<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Accounts\AdminAccessRequests;
use App\Application\Cities\CityDirectory;
use App\Application\Reporting\LiveOperationsBoard;
use App\Application\Settlements\CashLimitReport;
use App\Domain\Accounts\Permission;
use App\Domain\Orders\OrderStatus;
use App\Domain\Restaurants\CommissionInForce;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverPayoutAccount;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderRating;
use App\Models\Restaurant;
use App\Models\RestaurantDocument;
use App\Models\RestaurantPayoutAccount;
use App\Models\SupportCase;
use App\Models\SupportChat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The operations home of the admin console (admin design close-out).
 *
 * What the overview page needs that GET /admin/dashboard does not already
 * give: today's figures beside the same weekday last week (up to the same
 * time of day, so a morning is never compared with a whole day), orders by
 * hour for both days, the average delivery time, the support queue, late
 * orders, and how many items wait in each review queue.
 *
 * Plain definitions, as the page explains them:
 *  - orders: orders placed (any outcome);
 *  - order value (GMV): the total of orders placed and not cancelled, in the
 *    city's own currency only (dollars and francs are never added);
 *  - average delivery time: from placing to delivery, for orders delivered
 *    today;
 *  - late: as the live operations map counts it (LiveOperationsBoard).
 *
 * POS failures are not counted here: they belong to the integrations module,
 * which this one may not read. The page takes them from GET
 * /admin/integrations, for the people allowed to open it.
 */
final class DashboardSummaryController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    /** At most this many late orders listed by name; the rest are counted. */
    private const LATE_LISTED = 5;

    public function __construct(
        private readonly LiveOperationsBoard $board,
        private readonly AdminAccessRequests $accessRequests,
        private readonly CashLimitReport $cashLimits,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDashboardView);

        $request->validate(['city_id' => ['nullable', 'uuid']]);
        $city = $request->filled('city_id')
            ? $this->inAdminCities(City::query(), 'id')->where('public_id', (string) $request->query('city_id'))->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound))
            : null;
        /*
         * An administrator limited to cities sees one of theirs, never the
         * whole platform, as on GET /admin/dashboard (tracker B1; security
         * review): their first city unless they chose. Without this a city
         * manager read every city's figures, late orders and escalations.
         */
        $mine = $this->adminCityIds();
        if ($city === null && $mine !== null) {
            $city = City::query()->whereKey($mine[0] ?? 0)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        }
        $cityId = $city?->getKey();
        $currency = app(CityDirectory::class)->currency($cityId);
        $tz = app(CityDirectory::class)->timezone($cityId);

        $now = CarbonImmutable::now($tz);
        $today = $now->startOfDay();
        $lastWeek = $today->subWeek();
        // The same moment of the day, a week ago.
        $lastWeekNow = $now->subWeek();

        $orders = fn (): Builder => Order::query()
            ->when($cityId !== null, fn ($q) => $q->whereHas('branch', fn ($b) => $b->where('city_id', $cityId)));

        $board = $this->board->snapshot(['city' => $city?->getAttribute('public_id')], false, $this->adminCityIds());
        $late = array_values(array_filter($board['orders'], fn (array $o): bool => (bool) $o['late']));

        return ApiResponse::data([
            'generated_at' => $now->toIso8601String(),
            'currency' => $currency,
            'timezone' => $tz,

            'today' => $this->day($orders, $today, $now, $currency),
            'same_day_last_week' => $this->day($orders, $lastWeek, $lastWeekNow, $currency),

            'live' => [
                'active_orders' => $orders()->whereIn('status', ['placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up'])->count(),
                'late_orders' => $board['counts']['late'],
                'waiting_for_driver' => $board['counts']['waiting_for_driver'],
                'online_drivers' => $board['counts']['online_drivers'],
                'free_drivers' => $board['counts']['free_drivers'],
                // Handed to operations by the system (report R1, P3, bug 6).
                'escalated' => $this->escalated($cityId)->count(),
            ],

            // The ones waiting longest first, a few by name (deliveries:escalate).
            'escalated' => $this->escalated($cityId)->with('order.branch.restaurant')
                ->orderBy('escalated_at')->limit(self::LATE_LISTED)->get()
                ->map(fn (Delivery $d): array => [
                    'delivery_id' => (string) $d->getAttribute('public_id'),
                    'order_reference' => $d->orderReference(),
                    'restaurant' => $d->order?->branch?->restaurant?->name,
                    'reason' => $d->getAttribute('escalation_reason'),
                    'escalated_at' => $d->getAttribute('escalated_at')?->toIso8601String(),
                ])->values()->all(),

            'by_hour' => [
                'today' => $this->byHour($orders, $today, $now),
                'same_day_last_week' => $this->byHour($orders, $lastWeek, $lastWeek->endOfDay()),
            ],

            'support' => [
                'open_cases' => SupportCase::query()->where('status', '!=', 'resolved')
                    ->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId))->count(),
                'waiting_chats' => SupportChat::query()->where('status', 'waiting')->count(),
            ],

            // The oldest-late first is what the live map shows; the page lists a few.
            'late_orders' => array_map(fn (array $o): array => [
                'delivery_id' => $o['delivery_id'],
                'order_reference' => $o['order_reference'],
                'restaurant' => $o['restaurant'],
                'late_reason' => $o['late_reason'],
                'minutes_late' => $o['minutes_late'],
            ], array_slice($late, 0, self::LATE_LISTED)),

            // Work waiting for a decision, each with its own page.
            'queues' => [
                'drivers_kyc' => Driver::query()->where('kyc_status', 'pending')
                    ->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId))->count(),
                'restaurant_documents' => RestaurantDocument::query()->where('status', 'pending')->count(),
                'driver_payout_accounts' => DriverPayoutAccount::query()->where('status', 'pending')->count(),
                'restaurant_payout_accounts' => RestaurantPayoutAccount::query()->where('status', 'pending')->count(),
                'offers_to_review' => Offer::query()->where('review_status', 'pending')->count(),
                'reported_reviews' => OrderRating::query()->reportedAndUnhandled()->count(),
                'network_requests' => $this->accessRequests->waitingCount(),
                // Live restaurants earning TastyLife nothing: no commission
                // rule in force (QA S2).
                'restaurants_without_commission' => Restaurant::query()
                    ->where('status', RestaurantStatus::Active->value)
                    ->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId))
                    ->whereNotIn('id', app(CommissionInForce::class)->restaurantIds())
                    ->count(),
                // Drivers holding more cash than their city allows (B2).
                'drivers_over_cash_limit' => count(array_filter(
                    $this->cashLimits->driversToCallIn(),
                    fn (array $d): bool => $d['level'] === 'over',
                )),
            ],
        ]);
    }

    /**
     * Live deliveries the system handed to operations, in the city if one
     * is chosen.
     *
     * @return Builder<Delivery>
     */
    private function escalated(?int $cityId): Builder
    {
        return Delivery::query()
            ->whereNotNull('escalated_at')
            ->whereNotIn('stage', ['delivered', 'cancelled', 'reassigned'])
            ->when($cityId !== null, fn ($q) => $q->whereHas('order.branch', fn ($b) => $b->where('city_id', $cityId)));
    }

    /**
     * One day's figures from its start up to $until.
     *
     * @param  callable(): Builder<Order>  $orders
     * @return array{orders: int, gmv_minor: int, delivered: int, cancelled: int, average_delivery_minutes: ?int}
     */
    private function day(callable $orders, CarbonImmutable $from, CarbonImmutable $until, string $currency): array
    {
        $start = $from->utc();
        $end = $until->utc();

        $row = $orders()
            ->where('placed_at', '>=', $start)
            ->where('placed_at', '<=', $end)
            ->selectRaw('count(*) as orders')
            ->selectRaw('coalesce(sum(total_centimes) filter (where status <> ? and currency = ?), 0) as gmv', [OrderStatus::Cancelled->value, $currency])
            ->toBase()->first();

        $delivered = $orders()->where('status', OrderStatus::Delivered)
            ->where('delivered_at', '>=', $start)->where('delivered_at', '<=', $end)
            ->selectRaw('count(*) as n')
            ->selectRaw('avg(extract(epoch from (delivered_at - placed_at))) as seconds')
            ->toBase()->first();

        $seconds = $delivered->seconds ?? null;

        return [
            'orders' => (int) ($row->orders ?? 0),
            'gmv_minor' => (int) ($row->gmv ?? 0),
            'delivered' => (int) ($delivered->n ?? 0),
            'cancelled' => $orders()->where('status', OrderStatus::Cancelled)
                ->where('cancelled_at', '>=', $start)->where('cancelled_at', '<=', $end)->count(),
            'average_delivery_minutes' => $seconds === null ? null : (int) round(((float) $seconds) / 60),
        ];
    }

    /**
     * Orders placed in each hour of the day on the city's clock, 0 to 23.
     * Hours not reached yet today are left out rather than shown as zero.
     *
     * @param  callable(): Builder<Order>  $orders
     * @return list<array{hour: int, orders: int}>
     */
    private function byHour(callable $orders, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $tz = $from->getTimezone()->getName();

        $counts = $orders()
            ->where('placed_at', '>=', $from->utc())
            ->where('placed_at', '<=', $until->utc())
            ->selectRaw('extract(hour from placed_at at time zone ?)::int as hour, count(*) as n', [$tz])
            ->groupBy('hour')
            ->toBase()->get()
            ->mapWithKeys(fn ($r): array => [(int) $r->hour => (int) $r->n]);

        $hours = [];
        for ($hour = 0; $hour <= $until->hour; $hour++) {
            $hours[] = ['hour' => $hour, 'orders' => (int) ($counts[$hour] ?? 0)];
        }

        return $hours;
    }
}
