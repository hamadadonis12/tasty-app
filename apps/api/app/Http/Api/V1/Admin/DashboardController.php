<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CityDirectory;
use App\Domain\Accounts\Permission;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\PromotionState;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Delivery;
use App\Models\DeliveryFailure;
use App\Models\DispatchAttempt;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\RestaurantApplication;
use App\Models\RiskFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DashboardController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDashboardView);

        /*
         * One city, or all of them (audit G-117). Money is never summed
         * across currencies (audit G-122): the headline figures are the
         * city's own currency, and every currency is listed apart.
         */
        $request->validate(['city_id' => ['nullable', 'uuid']]);
        $city = $request->filled('city_id')
            ? $this->inAdminCities(City::query(), 'id')->where('public_id', (string) $request->query('city_id'))->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound))
            : null;
        // An administrator limited to cities sees one of theirs, never the
        // whole platform (tracker B1): their first city unless they chose.
        $mine = $this->adminCityIds();
        if ($city === null && $mine !== null) {
            $city = City::query()->whereKey($mine[0] ?? 0)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        }
        $cityId = $city?->getKey();
        $currency = app(CityDirectory::class)->currency($cityId);
        // The city's clock, the default city's for all of them (audit G-117).
        $tz = app(CityDirectory::class)->timezone($cityId);
        $orders = fn () => Order::query()->when($cityId !== null, fn ($q) => $q->whereHas('branch', fn ($b) => $b->where('city_id', $cityId)));
        $drivers = fn () => Driver::query()->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId));

        $today = now($tz)->startOfDay()->utc();
        $liveStages = ['offerPending', 'assigned', 'toRestaurant', 'atRestaurant', 'pickedUp', 'toCustomer', 'arrived', 'handover'];

        $offersToday = self::inCity(DispatchOffer::where('offered_at', '>=', $today), 'delivery.order.branch.city_id', $cityId);
        $offerCount = (clone $offersToday)->count();
        $acceptedCount = (clone $offersToday)->where('status', 'accepted')->count();

        return ApiResponse::data([
            'orders' => [
                'live' => $orders()->whereIn('status', ['placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up'])->count(),
                'delivered_today' => $orders()->where('status', OrderStatus::Delivered)->where('delivered_at', '>=', $today)->count(),
                'cancelled_today' => $orders()->where('status', OrderStatus::Cancelled)->where('cancelled_at', '>=', $today)->count(),
            ],

            'deliveries' => [
                'in_flight' => self::inCity(Delivery::whereIn('stage', $liveStages), 'order.branch.city_id', $cityId)->count(),
                /*
                 * A live delivery that has not moved for fifteen minutes. This
                 * is the number an operator actually acts on - "deliveries in
                 * flight" is context, "stuck" is a queue of work.
                 */
                'stuck' => self::inCity(Delivery::query()->stuck(), 'order.branch.city_id', $cityId)->count(),
                'unassigned' => self::inCity(Delivery::where('stage', 'offerPending')->whereNull('driver_id'), 'order.branch.city_id', $cityId)->count(),
            ],

            'drivers' => [
                'online' => $drivers()->where('availability', 'online')->count(),
                'offline' => $drivers()->where('availability', 'offline')->count(),
                'awaiting_kyc' => $drivers()->where('kyc_status', 'pending')->count(),
                // Online, approved, but with a fix older than the TTL. They
                // look available and are not dispatchable, which is a support
                // call waiting to happen.
                'stale_location' => $drivers()->where('availability', 'online')
                    ->whereHas('currentLocation', fn ($q) => $q->where(
                        'recorded_at', '<', now()->subSeconds((int) config('dispatch.location_ttl_seconds'))
                    ))->count(),
            ],

            'dispatch' => [
                'offers_today' => $offerCount,
                'accepted_today' => $acceptedCount,
                'acceptance_rate' => $offerCount > 0 ? round(($acceptedCount / $offerCount) * 100, 1) : null,
                'failed_attempts_today' => self::inCity(DispatchAttempt::where('occurred_at', '>=', $today), 'delivery.order.branch.city_id', $cityId)
                    ->where('outcome', 'no_drivers_available')->count(),
            ],

            // Work waiting for an operator from the operations features
            // (audits G-118, G-120, G-121, G-131).
            'attention' => [
                'failed_deliveries' => self::inCity(DeliveryFailure::query(), 'order.branch.city_id', $cityId)->where('status', 'open')->count(),
                'risk_flags' => RiskFlag::query()->where('status', 'open')->count(),
                'orders_on_hold' => $orders()->whereNotNull('risk_hold_at')->whereNull('risk_released_at')
                    ->whereNotIn('status', ['delivered', 'cancelled'])->count(),
                'restaurant_applications' => RestaurantApplication::query()->where('status', 'submitted')->count(),
                'restaurants_ready_to_open' => self::inCity(Restaurant::query(), 'city_id', $cityId)->where('status', RestaurantStatus::Pending)
                    ->whereNotNull('setup_submitted_at')->count(),
                'documents_expiring' => self::inCity(DriverDocument::query(), 'driver.city_id', $cityId)->where('status', 'approved')->whereNotNull('expires_on')
                    ->where('expires_on', '<=', now($tz)->addDays(14)->toDateString())->count(),
            ],

            'restaurants' => [
                'active' => Restaurant::where('status', RestaurantStatus::Active)->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId))->count(),
                'pending' => Restaurant::where('status', RestaurantStatus::Pending)->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId))->count(),
                'suspended' => Restaurant::where('status', RestaurantStatus::Suspended)->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId))->count(),
            ],

            'promotions' => [
                'active' => Promotion::where('state', PromotionState::Active)->count(),
                'scheduled' => Promotion::where('state', PromotionState::Scheduled)->count(),
            ],

            'city' => $city?->getAttribute('public_id'),
            'currency' => $currency,

            'earnings' => [
                'paid_today_centimes' => (int) $this->earningsToday($today, $cityId)->where('currency', $currency)->sum('amount_centimes'),
                'paid_today_by_currency' => $this->earningsToday($today, $cityId)
                    ->selectRaw('currency, sum(amount_centimes) as total')->groupBy('currency')->orderBy('currency')->toBase()->get()
                    ->mapWithKeys(fn ($row): array => [(string) $row->currency => (int) $row->total])->all(),
                // Deliveries paid; tips (tracker #54) are in the sums above.
                'entries_today' => $this->earningsToday($today, $cityId)->where('kind', DriverEarning::DELIVERY)->count(),
            ],

            // The last 14 days across every restaurant, on the city's
            // calendar, quiet days included.
            'trend' => $this->trend($cityId, $currency, $tz),

            // Who sold the most in the last 30 days.
            'top_restaurants' => Order::query()
                ->where('orders.status', OrderStatus::Delivered)
                // In the headline currency only: dollars and francs are
                // not ranked against each other.
                ->where('orders.currency', $currency)
                ->when($cityId !== null, fn ($q) => $q->where('branches.city_id', $cityId))
                ->where('orders.placed_at', '>=', now()->subDays(30))
                ->join('branches', 'branches.id', '=', 'orders.branch_id')
                ->join('restaurants', 'restaurants.id', '=', 'branches.restaurant_id')
                ->selectRaw('restaurants.name, count(*) as orders, sum(orders.total_centimes) as revenue')
                ->groupBy('restaurants.name')
                ->orderByDesc('revenue')
                ->limit(5)
                ->toBase()
                ->get()
                ->map(fn ($row): array => [
                    'name' => $row->name,
                    'orders' => (int) $row->orders,
                    'revenue_centimes' => (int) $row->revenue,
                    'currency' => $currency,
                ])->all(),

            /*
             * Each restaurant today (design 2027, "Best restaurants today"):
             * orders placed, delivered sales, refused or timed-out orders and
             * average preparation today, and delivered sales over 14 days.
             * The busiest eight by today's sales, then by 14 days.
             */
            'restaurants_today' => $this->restaurantsToday($cityId, $currency, $today, now($tz)->subDays(13)->startOfDay()->utc()),
        ]);
    }

    /**
     * @return list<array{name: string, orders_today: int, sales_today_centimes: int, refused_today: int, average_prep_minutes: ?int, sales_14_days_centimes: int, currency: string}>
     */
    private function restaurantsToday(?int $cityId, string $currency, \DateTimeInterface $today, \DateTimeInterface $fortnight): array
    {
        $refused = [CancellationReason::ItemUnavailable->value, CancellationReason::KitchenClosed->value, CancellationReason::TooBusy->value, CancellationReason::NotAccepted->value];
        $in = implode(',', array_fill(0, count($refused), '?'));

        return Order::query()
            ->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->join('restaurants', 'restaurants.id', '=', 'branches.restaurant_id')
            ->when($cityId !== null, fn ($q) => $q->where('branches.city_id', $cityId))
            ->where('orders.placed_at', '>=', $fortnight)
            ->where('orders.currency', $currency)
            ->selectRaw('restaurants.name')
            ->selectRaw('count(*) filter (where orders.placed_at >= ?) as orders_today', [$today])
            ->selectRaw("coalesce(sum(orders.total_centimes) filter (where orders.placed_at >= ? and orders.status = 'delivered'), 0) as sales_today", [$today])
            ->selectRaw("count(*) filter (where orders.placed_at >= ? and orders.accepted_at is null and orders.cancellation_code in ({$in})) as refused_today", array_merge([$today], $refused))
            ->selectRaw('avg(extract(epoch from (orders.ready_at - orders.accepted_at)) / 60) filter (where orders.placed_at >= ? and orders.ready_at > orders.accepted_at) as prep', [$today])
            ->selectRaw("coalesce(sum(orders.total_centimes) filter (where orders.status = 'delivered'), 0) as sales_fortnight")
            ->groupBy('restaurants.name')
            ->orderByDesc('sales_today')
            ->orderByDesc('sales_fortnight')
            ->limit(8)
            ->toBase()
            ->get()
            ->map(fn ($row): array => [
                'name' => (string) $row->name,
                'orders_today' => (int) $row->orders_today,
                'sales_today_centimes' => (int) $row->sales_today,
                'refused_today' => (int) $row->refused_today,
                'average_prep_minutes' => $row->prep === null ? null : (int) round((float) $row->prep),
                'sales_14_days_centimes' => (int) $row->sales_fortnight,
                'currency' => $currency,
            ])->values()->all();
    }

    /** @return Builder<DriverEarning> */
    private function earningsToday(\DateTimeInterface $today, ?int $cityId): Builder
    {
        return DriverEarning::query()
            ->where('earned_at', '>=', $today)
            ->when($cityId !== null, fn ($q) => $q->whereHas('driver', fn ($d) => $d->where('city_id', $cityId)));
    }

    /**
     * @return list<array{date: string, orders: int, delivered: int, revenue_centimes: int}>
     */
    private function trend(?int $cityId, string $currency, string $tz): array
    {
        $start = now($tz)->subDays(13)->startOfDay();

        $rows = Order::query()
            ->where('placed_at', '>=', $start->copy()->utc())
            ->when($cityId !== null, fn ($q) => $q->whereHas('branch', fn ($b) => $b->where('city_id', $cityId)))
            ->selectRaw("to_char(placed_at at time zone ?, 'YYYY-MM-DD') as day", [$tz])
            ->selectRaw('count(*) as orders')
            ->selectRaw("count(*) filter (where status = 'delivered') as delivered")
            ->selectRaw("coalesce(sum(total_centimes) filter (where status = 'delivered' and currency = ?), 0) as revenue", [$currency])
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $days = [];
        for ($day = $start->copy(); $day->lte(now($tz)); $day->addDay()) {
            $row = $rows->get($day->format('Y-m-d'));
            $days[] = [
                'date' => $day->format('Y-m-d'),
                'orders' => (int) ($row->orders ?? 0),
                'delivered' => (int) ($row->delivered ?? 0),
                'revenue_centimes' => (int) ($row->revenue ?? 0),
            ];
        }

        return $days;
    }

    /**
     * Keep a count to the chosen city, through the path to its city column.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function inCity(Builder $query, string $path, ?int $cityId): Builder
    {
        if ($cityId === null) {
            return $query;
        }

        $dot = strrpos($path, '.');

        return $dot === false
            ? $query->where($query->qualifyColumn($path), $cityId)
            : $query->whereHas(substr($path, 0, $dot), fn (Builder $q) => $q->where($q->qualifyColumn(substr($path, $dot + 1)), $cityId));
    }
}
