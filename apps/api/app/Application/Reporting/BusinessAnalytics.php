<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Domain\Orders\CancellationReason;
use App\Models\City;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How the business is doing over a period, for the owner (tracker G-82,
 * G-74).
 *
 * Orders per day, how many arrived and how many were cancelled (and why),
 * what an order is worth on average in each currency, how many customers
 * were new, the busiest restaurants and how long delivery takes. Every
 * figure is something a person can say out loud: averages and shares, no
 * statistics vocabulary - the page explains each one.
 *
 * Days are the city's own (audit G-117); for all cities, the default
 * city's. Money is never added up across currencies (audit G-122). Orders
 * belong to the city of the branch that cooked them. Runs on whichever
 * connection is the default, which the route sets to the read replica.
 */
final class BusinessAnalytics
{
    /** The longest period one page may ask for. */
    public const MAX_DAYS = 366;

    /** "On time" for the share of deliveries that arrived quickly. */
    public const QUICK_MINUTES = 45;

    private const TOP_RESTAURANTS = 10;

    /**
     * @return array<string, mixed>
     */
    public function for(CarbonImmutable $from, CarbonImmutable $to, ?City $city, string $tz): array
    {
        $start = $from->setTimezone($tz)->startOfDay();
        $end = $to->setTimezone($tz)->addDay()->startOfDay();
        $cityId = $city?->getKey();

        $orders = fn (): Builder => DB::table('orders')
            ->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->when($cityId !== null, fn ($q) => $q->where('branches.city_id', $cityId))
            ->where('orders.created_at', '>=', $start->utc())
            ->where('orders.created_at', '<', $end->utc());

        $days = $this->perDay($orders(), $start, $end, $tz);
        $total = array_sum(array_column($days, 'orders'));
        $delivered = array_sum(array_column($days, 'delivered'));
        $cancelled = array_sum(array_column($days, 'cancelled'));

        return [
            'period' => [
                'from' => $start->toDateString(),
                'to' => $end->subDay()->toDateString(),
                'days' => count($days),
                'timezone' => $tz,
                'city' => $city === null ? null : ['id' => $city->getAttribute('public_id'), 'name' => $city->getAttribute('name')],
            ],
            'totals' => [
                'orders' => $total,
                'delivered' => $delivered,
                'cancelled' => $cancelled,
                // Still open at the end of the period, or waiting now.
                'other' => max(0, $total - $delivered - $cancelled),
                // Whole percent of all orders placed in the period.
                'delivered_percent' => $total === 0 ? null : (int) round(100 * $delivered / $total),
                'cancelled_percent' => $total === 0 ? null : (int) round(100 * $cancelled / $total),
            ],
            'per_day' => $days,
            'average_order_value' => $this->averageOrderValue($orders()),
            'customers' => $this->customers($orders(), $start),
            'top_restaurants' => $this->topRestaurants($orders()),
            'by_cuisine' => $this->byCuisine($orders()),
            'delivery_time' => $this->deliveryTime($orders()),
            'cancellation_reasons' => $this->cancellationReasons($orders(), $cancelled),
        ];
    }

    /** @return list<array{date: string, orders: int, delivered: int, cancelled: int}> */
    private function perDay(Builder $orders, CarbonImmutable $start, CarbonImmutable $end, string $tz): array
    {
        $counted = $orders
            ->selectRaw("to_char(orders.created_at at time zone ?, 'YYYY-MM-DD') as day", [$tz])
            ->selectRaw('count(*) as orders')
            ->selectRaw("count(*) filter (where orders.status = 'delivered') as delivered")
            ->selectRaw("count(*) filter (where orders.status = 'cancelled') as cancelled")
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        // Every day of the period, so a day with no orders shows as zero
        // rather than vanishing from the chart.
        $days = [];
        foreach (CarbonPeriod::create($start, '1 day', $end->subDay()) as $day) {
            $key = $day->format('Y-m-d');
            $row = $counted->get($key);
            $days[] = [
                'date' => $key,
                'orders' => (int) ($row->orders ?? 0),
                'delivered' => (int) ($row->delivered ?? 0),
                'cancelled' => (int) ($row->cancelled ?? 0),
            ];
        }

        return $days;
    }

    /**
     * What a delivered order was worth on average, per currency: everything
     * the customer paid (food, fees and tax, less discounts) divided by the
     * number of delivered orders.
     *
     * @return list<array{currency: string, orders: int, total_centimes: int, average_centimes: int}>
     */
    private function averageOrderValue(Builder $orders): array
    {
        return $orders
            ->where('orders.status', 'delivered')
            ->selectRaw('orders.currency as currency, count(*) as orders, sum(orders.total_centimes) as total')
            ->groupBy('orders.currency')
            ->orderBy('orders.currency')
            ->get()
            ->map(fn ($r): array => [
                'currency' => (string) $r->currency,
                'orders' => (int) $r->orders,
                'total_centimes' => (int) $r->total,
                'average_centimes' => (int) round((int) $r->total / max(1, (int) $r->orders)),
            ])->values()->all();
    }

    /**
     * Of the people who ordered in the period: how many ordered for the very
     * first time (anywhere on TastyLife), and how many had ordered before.
     *
     * @return array{ordered: int, new: int, returning: int, new_percent: int|null}
     */
    private function customers(Builder $orders, CarbonImmutable $start): array
    {
        $ordered = $orders->select('orders.customer_id')->distinct();

        $row = DB::query()
            ->fromSub($ordered, 'p')
            ->joinSub(
                DB::table('orders')->select('customer_id')->selectRaw('min(created_at) as first_at')
                    ->whereIn('customer_id', DB::query()->fromSub($ordered, 'q')->select('customer_id'))
                    ->groupBy('customer_id'),
                'f',
                'f.customer_id',
                '=',
                'p.customer_id',
            )
            ->selectRaw('count(*) as ordered')
            ->selectRaw('count(*) filter (where f.first_at >= ?) as new', [$start->utc()])
            ->first();

        $all = (int) ($row->ordered ?? 0);
        $new = (int) ($row->new ?? 0);

        return [
            'ordered' => $all,
            'new' => $new,
            'returning' => $all - $new,
            'new_percent' => $all === 0 ? null : (int) round(100 * $new / $all),
        ];
    }

    /**
     * The restaurants with the most delivered orders, with what those
     * orders came to in each currency.
     *
     * @return list<array<string, mixed>>
     */
    private function topRestaurants(Builder $orders): array
    {
        $rows = $orders
            ->join('restaurants', 'restaurants.id', '=', 'branches.restaurant_id')
            ->where('orders.status', 'delivered')
            ->select('restaurants.public_id', 'restaurants.name', 'orders.currency')
            ->selectRaw('count(*) as orders, sum(orders.total_centimes) as total')
            ->groupBy('restaurants.public_id', 'restaurants.name', 'orders.currency')
            ->get();

        $byRestaurant = [];
        foreach ($rows as $r) {
            $id = (string) $r->public_id;
            $byRestaurant[$id] ??= ['id' => $id, 'name' => (string) $r->name, 'delivered' => 0, 'sales' => []];
            $byRestaurant[$id]['delivered'] += (int) $r->orders;
            $byRestaurant[$id]['sales'][] = ['currency' => (string) $r->currency, 'total_centimes' => (int) $r->total];
        }

        usort($byRestaurant, fn (array $a, array $b): int => [$b['delivered'], $a['name']] <=> [$a['delivered'], $b['name']]);

        return array_slice($byRestaurant, 0, self::TOP_RESTAURANTS);
    }

    /**
     * Delivered orders and sales by the restaurant's cuisines. A restaurant
     * listed under two cuisines counts in both, so the shares can add up to
     * more than the whole.
     *
     * @return list<array{code: string, name: string, delivered: int, sales: list<array{currency: string, total_centimes: int}>}>
     */
    private function byCuisine(Builder $orders): array
    {
        $name = app()->getLocale() === 'fr' ? 'cuisines.name_fr' : 'cuisines.name_en';
        $rows = $orders
            ->join('restaurant_cuisines', 'restaurant_cuisines.restaurant_id', '=', 'branches.restaurant_id')
            ->join('cuisines', 'cuisines.id', '=', 'restaurant_cuisines.cuisine_id')
            ->where('orders.status', 'delivered')
            ->select('cuisines.code', 'orders.currency')
            ->selectRaw("max({$name}) as name, count(*) as orders, sum(orders.total_centimes) as total")
            ->groupBy('cuisines.code', 'orders.currency')
            ->get();

        $byCode = [];
        foreach ($rows as $r) {
            $code = (string) $r->code;
            $byCode[$code] ??= ['code' => $code, 'name' => (string) $r->name, 'delivered' => 0, 'sales' => []];
            $byCode[$code]['delivered'] += (int) $r->orders;
            $byCode[$code]['sales'][] = ['currency' => (string) $r->currency, 'total_centimes' => (int) $r->total];
        }

        usort($byCode, fn (array $a, array $b): int => [$b['delivered'], $a['name']] <=> [$a['delivered'], $b['name']]);

        return array_slice($byCode, 0, 8);
    }

    /**
     * From the moment the customer placed the order to the moment it was
     * handed over, for delivered orders brought by a driver (not pickups).
     *
     * @return array{orders: int, average_minutes: int|null, quick_minutes: int, quick_percent: int|null}
     */
    private function deliveryTime(Builder $orders): array
    {
        $row = $orders
            ->where('orders.status', 'delivered')
            ->where('orders.fulfilment', 'delivery')
            ->whereNotNull('orders.delivered_at')
            ->selectRaw('count(*) as orders')
            ->selectRaw('avg(extract(epoch from (orders.delivered_at - coalesce(orders.placed_at, orders.created_at)))) as seconds')
            ->selectRaw('count(*) filter (where orders.delivered_at - coalesce(orders.placed_at, orders.created_at) <= make_interval(mins => ?)) as quick', [self::QUICK_MINUTES])
            ->first();

        $count = (int) ($row->orders ?? 0);

        return [
            'orders' => $count,
            'average_minutes' => $count === 0 ? null : (int) round(((float) $row->seconds) / 60),
            'quick_minutes' => self::QUICK_MINUTES,
            'quick_percent' => $count === 0 ? null : (int) round(100 * (int) $row->quick / $count),
        ];
    }

    /** @return list<array{code: string, label: string, orders: int, percent: int}> */
    private function cancellationReasons(Builder $orders, int $cancelled): array
    {
        return $orders
            ->where('orders.status', 'cancelled')
            ->selectRaw("coalesce(orders.cancellation_code, 'unknown') as code, count(*) as orders")
            ->groupBy('code')
            ->orderByDesc('orders')
            ->orderBy('code')
            ->get()
            ->map(fn ($r): array => [
                'code' => (string) $r->code,
                'label' => CancellationReason::tryFrom((string) $r->code)?->label() ?? __('No reason recorded'),
                'orders' => (int) $r->orders,
                'percent' => $cancelled === 0 ? 0 : (int) round(100 * (int) $r->orders / $cancelled),
            ])->values()->all();
    }
}
