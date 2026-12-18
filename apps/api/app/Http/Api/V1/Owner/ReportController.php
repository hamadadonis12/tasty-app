<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Cities\CityDirectory;
use App\Application\Reporting\ReportCsv;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class ReportController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly RestaurantAccess $access,
        private readonly CityDirectory $cities,
    ) {}

    /**
     * Single-branch or combined reporting.
     *
     * Combined is explicitly read-only, and is the only place "all" is a valid
     * scope - every writable endpoint refuses it.
     */
    public function __invoke(Request $request, string $branch): JsonResponse
    {
        return ApiResponse::data($this->build($request, $branch));
    }

    /**
     * The same figures as a spreadsheet (restaurant portal, "Sales reports"):
     * one file with a section per table, headings in the reader's language,
     * amounts in the currency's main unit (francs, dollars) rather than
     * centimes.
     */
    public function export(Request $request, string $branch): Response
    {
        $report = $this->build($request, $branch);
        $name = 'tastylife-sales-'.substr((string) $report['from'], 0, 10).'-'.substr((string) $report['to'], 0, 10).'.csv';

        return response(ReportCsv::render($report), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
        ]);
    }

    /** @return array<string, mixed> */
    private function build(Request $request, string $branch): array
    {
        // Plain sentences, shown beside the dates (staging report, S10).
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ], [
            'from.date' => __('Enter a real date.'),
            'to.date' => __('Enter a real date.'),
            'to.after_or_equal' => __('The end date must be on or after the start date.'),
        ]);

        if (! $request->user()->hasPermissionTo(Permission::OwnerReportView->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $branches = $branch === 'all'
            ? $this->access->branchesFor($this->user($request))->sortBy('id')->values()
            : collect([$this->branchFor($request, $branch)]);
        $branchIds = $branches->pluck('id');

        /*
         * Days on the branch's own clock (audit G-117): a day in Lubumbashi
         * starts an hour before one in Kinshasa. The combined view uses its
         * first branch's, as the owner's dashboard does.
         */
        $tz = $this->timezoneOf($branches->first());
        $from = isset($validated['from']) ? Carbon::parse($validated['from'], $tz)->startOfDay() : now($tz)->subDays(30)->startOfDay();
        $to = isset($validated['to']) ? Carbon::parse($validated['to'], $tz)->endOfDay() : now($tz)->endOfDay();

        // A year at most (audit NF-009): a range of decades built a row per
        // day and could take the server down.
        if ($from->diffInDays($to) > 366) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'to' => [__('Choose a period of one year or less.')],
            ]);
        }

        // A mobile-money order that was never paid never reached the
        // restaurant, so it is not in its figures either (tracker RM-21).
        // Compared in UTC: a date bound to a query loses its offset.
        $base = Order::whereIn('branch_id', $branchIds)->visibleToRestaurant()->whereBetween('placed_at', [$from->copy()->utc(), $to->copy()->utc()]);

        $delivered = (clone $base)->where('status', OrderStatus::Delivered);
        $deliveredCount = (clone $delivered)->count();

        /*
         * Francs and dollars are never added together (audit NF-127, NF-050).
         * The headline figures are in the currency the branch sells in - the
         * first branch's for the combined view, as for its clock - and every
         * currency is listed apart, like the admin dashboard does. They used
         * to be francs only, so a dollar restaurant's headline read zero.
         */
        $currency = $this->currencyOf($branches->first());
        $byCurrency = (clone $delivered)
            ->selectRaw("coalesce(currency, 'CDF') as cur, count(*) as orders, coalesce(sum(total_centimes), 0) as revenue")
            ->groupBy('cur')
            ->toBase()
            ->get()
            ->keyBy('cur');
        $revenue = (int) ($byCurrency->get($currency)->revenue ?? 0);
        $headlineOrders = (int) ($byCurrency->get($currency)->orders ?? 0);

        $previousTo = $from->copy()->subSecond();
        $previousFrom = $previousTo->copy()->subDays(max(0, (int) $from->diffInDays($to)))->startOfDay();

        return [
            'scope' => $branch,
            'read_only' => $branch === 'all',
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),

            'orders_placed' => (clone $base)->count(),
            'orders_delivered' => $deliveredCount,
            'orders_cancelled' => (clone $base)->where('status', OrderStatus::Cancelled)->count(),
            'revenue_centimes' => $revenue,
            'currency' => $currency,
            'revenue_by_currency' => $byCurrency
                ->map(fn ($row): int => (int) $row->revenue)
                ->sortKeys()
                ->all(),

            // Guarded, because an empty period is a real and common case and
            // an average over zero orders is not a number. In the headline
            // currency; each currency's own average is listed apart.
            'average_order_centimes' => $headlineOrders > 0 ? (int) round($revenue / $headlineOrders) : 0,
            'average_order_by_currency' => $byCurrency
                ->map(fn ($row): int => (int) $row->orders > 0 ? (int) round((int) $row->revenue / (int) $row->orders) : 0)
                ->sortKeys()
                ->all(),

            'by_branch' => (clone $base)
                ->join('branches', 'orders.branch_id', '=', 'branches.id')
                // Delivered orders only, in the branch's own currency, which
                // each row names: cancelled orders and other currencies used
                // to be counted as revenue here.
                // Grouped by the branch itself, not its name: two branches both
                // called "Gombe" used to be added together (audit G-176).
                ->selectRaw("branches.id, branches.public_id, branches.name, branches.currency, count(*) as orders, coalesce(sum(orders.total_centimes) filter (where orders.status = 'delivered' and coalesce(orders.currency, 'CDF') = branches.currency), 0) as revenue")
                ->groupBy('branches.id', 'branches.public_id', 'branches.name', 'branches.currency')
                ->orderBy('branches.name')
                ->orderBy('branches.id')
                // Plain rows: a total per branch, not an order.
                ->toBase()
                ->get()
                ->map(fn ($row): array => [
                    'branch_id' => $row->public_id,
                    'branch' => $row->name,
                    'orders' => (int) $row->orders,
                    'revenue_centimes' => (int) $row->revenue,
                    'currency' => (string) $row->currency,
                ])->all(),

            /*
             * One row per day of the period, on the branch's calendar, with the
             * empty days filled in - a chart that skips a quiet Tuesday draws
             * a trend that never happened.
             */
            'daily' => $this->daily(clone $base, $from, $to, $tz, $currency),

            // Best sellers by quantity, delivered orders only. Revenue in the
            // headline currency, which each row names.
            'top_items' => OrderItem::query()
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereIn('order_items.order_id', (clone $delivered)->select('id'))
                ->selectRaw("order_items.name, sum(order_items.quantity) as quantity, coalesce(sum(order_items.line_total_centimes) filter (where coalesce(orders.currency, 'CDF') = ?), 0) as revenue", [$currency])
                ->groupBy('order_items.name')
                ->orderByDesc('quantity')
                ->orderBy('order_items.name')
                ->limit(5)
                ->toBase()
                ->get()
                ->map(fn ($row): array => [
                    'name' => $row->name,
                    'quantity' => (int) $row->quantity,
                    'revenue_centimes' => (int) $row->revenue,
                    'currency' => $currency,
                ])->all(),

            'cancellations' => (clone $base)->where('status', OrderStatus::Cancelled)
                // Grouped by the fixed code, so "out of stock" typed five ways
                // is one line, in the reader's language (audit NF-026).
                ->select('cancellation_code', DB::raw('count(*) as total'))
                ->groupBy('cancellation_code')
                ->get()
                ->map(fn ($row): array => [
                    'code' => $row->cancellation_code,
                    // Worded for the restaurant reading its report, not the
                    // customer's "You cancelled this order" (staging report, S17).
                    'reason' => CancellationReason::tryFrom((string) $row->cancellation_code)?->label() ?? __('Not recorded'),
                    'count' => (int) $row->getAttribute('total'),
                ])->all(),

            // Ten best sellers (top_items keeps its five for older portals).
            'best_dishes' => $this->bestDishes(clone $delivered, $currency, 10),

            /*
             * When orders come in: a count per day of the week (1 = Monday)
             * and hour, on the branch's clock, every cell present.
             */
            'busy_hours' => $this->busyHours(clone $base, $tz),

            /*
             * Sales by hour of the day over the period, on the branch's clock:
             * delivered orders in the headline currency, every hour present
             * (0-23). For one day it is that day's shape (the Today page).
             */
            'hourly' => $this->hourly(clone $delivered, $tz, $currency),

            /*
             * How the kitchen did over the period: orders it took (of those it
             * had to answer), orders ready by the time it promised, its
             * average preparation, and orders it refused or let time out.
             */
            'kitchen' => $this->kitchen(clone $base),

            // Customers' stars per week (Monday to Sunday), published ratings only.
            'ratings_trend' => $this->ratingsTrend($branchIds->all(), $from, $to, $tz),

            /*
             * The same length of time just before, to compare with: the
             * figures that matter for "better or worse than last time".
             */
            'previous' => ['from' => $previousFrom->toIso8601String(), 'to' => $previousTo->toIso8601String()]
                + $this->headline($branchIds->all(), $previousFrom, $previousTo, $currency),
            'current' => $this->headline($branchIds->all(), $from, $to, $currency),
        ];
    }

    /**
     * Orders, revenue, average basket, cancellations and stars for a period:
     * the figures compared with the period before.
     *
     * @param  list<int>  $branchIds
     * @return array{orders_placed: int, orders_delivered: int, orders_cancelled: int, revenue_centimes: int, average_order_centimes: int, average_rating: float|null, ratings: int}
     */
    private function headline(array $branchIds, Carbon $from, Carbon $to, string $currency): array
    {
        $row = Order::whereIn('branch_id', $branchIds)->visibleToRestaurant()
            ->whereBetween('placed_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->selectRaw('count(*) as placed')
            ->selectRaw("count(*) filter (where status = 'delivered') as delivered")
            ->selectRaw("count(*) filter (where status = 'cancelled') as cancelled")
            ->selectRaw("count(*) filter (where status = 'delivered' and coalesce(currency, 'CDF') = ?) as delivered_in_currency", [$currency])
            ->selectRaw("coalesce(sum(total_centimes) filter (where status = 'delivered' and coalesce(currency, 'CDF') = ?), 0) as revenue", [$currency])
            ->toBase()->first();

        $ratings = DB::table('order_ratings')->whereIn('branch_id', $branchIds)->where('status', 'published')
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->selectRaw('count(*) as n, avg(restaurant_score) as score')->first();

        $inCurrency = (int) ($row->delivered_in_currency ?? 0);
        $revenue = (int) ($row->revenue ?? 0);

        return [
            'orders_placed' => (int) ($row->placed ?? 0),
            'orders_delivered' => (int) ($row->delivered ?? 0),
            'orders_cancelled' => (int) ($row->cancelled ?? 0),
            'revenue_centimes' => $revenue,
            'average_order_centimes' => $inCurrency > 0 ? (int) round($revenue / $inCurrency) : 0,
            'average_rating' => (int) ($ratings->n ?? 0) > 0 ? round((float) $ratings->score, 2) : null,
            'ratings' => (int) ($ratings->n ?? 0),
        ];
    }

    /**
     * @param  Builder<Order>  $delivered
     * @return list<array{name: string, quantity: int, revenue_centimes: int, currency: string}>
     */
    private function bestDishes(Builder $delivered, string $currency, int $limit): array
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.order_id', $delivered->select('id'))
            ->selectRaw("order_items.name, sum(order_items.quantity) as quantity, coalesce(sum(order_items.line_total_centimes) filter (where coalesce(orders.currency, 'CDF') = ?), 0) as revenue", [$currency])
            ->groupBy('order_items.name')
            ->orderByDesc('quantity')
            ->orderBy('order_items.name')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn ($row): array => [
                'name' => (string) $row->name,
                'quantity' => (int) $row->quantity,
                'revenue_centimes' => (int) $row->revenue,
                'currency' => $currency,
            ])->values()->all();
    }

    /**
     * @param  Builder<Order>  $query
     * @return array{answered: int, accepted: int, refused: int, accepted_share: ?float, timed: int, on_time: int, on_time_share: ?float, average_prep_minutes: ?int}
     */
    private function kitchen(Builder $query): array
    {
        $refusedCodes = [CancellationReason::ItemUnavailable->value, CancellationReason::KitchenClosed->value, CancellationReason::TooBusy->value, CancellationReason::NotAccepted->value];

        $row = $query->toBase()->selectRaw(
            'count(*) filter (where accepted_at is not null) as accepted,
             count(*) filter (where accepted_at is null and cancellation_code in ('.implode(',', array_fill(0, count($refusedCodes), '?')).')) as refused,
             count(*) filter (where ready_at is not null and estimated_ready_at is not null) as timed,
             count(*) filter (where ready_at is not null and estimated_ready_at is not null and ready_at <= estimated_ready_at + interval \'1 minute\') as on_time,
             avg(extract(epoch from (ready_at - accepted_at)) / 60) filter (where ready_at is not null and accepted_at is not null and ready_at > accepted_at) as prep',
            $refusedCodes,
        )->first();

        $accepted = (int) ($row->accepted ?? 0);
        $refused = (int) ($row->refused ?? 0);
        $answered = $accepted + $refused;
        $timed = (int) ($row->timed ?? 0);
        $onTime = (int) ($row->on_time ?? 0);

        return [
            'answered' => $answered,
            'accepted' => $accepted,
            'refused' => $refused,
            'accepted_share' => $answered > 0 ? round($accepted / $answered, 4) : null,
            'timed' => $timed,
            'on_time' => $onTime,
            'on_time_share' => $timed > 0 ? round($onTime / $timed, 4) : null,
            'average_prep_minutes' => $row->prep === null ? null : (int) round((float) $row->prep),
        ];
    }

    /**
     * @param  Builder<Order>  $query
     * @return list<array{hour: int, orders: int, revenue_centimes: int}>
     */
    private function hourly(Builder $query, string $tz, string $currency): array
    {
        $rows = $query
            ->whereRaw("coalesce(currency, 'CDF') = ?", [$currency])
            ->selectRaw('extract(hour from placed_at at time zone ?)::int as hr', [$tz])
            ->selectRaw('count(*) as n, coalesce(sum(total_centimes), 0) as revenue')
            ->groupBy('hr')
            ->toBase()
            ->get()
            ->keyBy('hr');

        $hours = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $row = $rows->get($hour);
            $hours[] = ['hour' => $hour, 'orders' => (int) ($row->n ?? 0), 'revenue_centimes' => (int) ($row->revenue ?? 0)];
        }

        return $hours;
    }

    /**
     * @param  Builder<Order>  $query
     * @return list<array{day: int, hour: int, orders: int}>
     */
    private function busyHours(Builder $query, string $tz): array
    {
        $rows = $query
            ->selectRaw('extract(isodow from placed_at at time zone ?)::int as dow', [$tz])
            ->selectRaw('extract(hour from placed_at at time zone ?)::int as hr', [$tz])
            ->selectRaw('count(*) as n')
            ->groupBy('dow', 'hr')
            ->toBase()
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->dow][(int) $row->hr] = (int) $row->n;
        }

        $cells = [];
        for ($day = 1; $day <= 7; $day++) {
            for ($hour = 0; $hour < 24; $hour++) {
                $cells[] = ['day' => $day, 'hour' => $hour, 'orders' => $counts[$day][$hour] ?? 0];
            }
        }

        return $cells;
    }

    /**
     * @param  list<int>  $branchIds
     * @return list<array{week_of: string, ratings: int, average: float|null}>
     */
    private function ratingsTrend(array $branchIds, Carbon $from, Carbon $to, string $tz): array
    {
        $rows = DB::table('order_ratings')->whereIn('branch_id', $branchIds)->where('status', 'published')
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->selectRaw("to_char(date_trunc('week', created_at at time zone ?), 'YYYY-MM-DD') as week", [$tz])
            ->selectRaw('count(*) as n, avg(restaurant_score) as score')
            ->groupBy('week')
            ->get()
            ->keyBy('week');

        $weeks = [];
        $last = Carbon::parse($to->toDateString(), $tz);
        for ($week = Carbon::parse($from->toDateString(), $tz)->startOfWeek(Carbon::MONDAY); $week->lte($last); $week->addWeek()) {
            $key = $week->format('Y-m-d');
            $row = $rows->get($key);
            $weeks[] = [
                'week_of' => $key,
                'ratings' => (int) ($row->n ?? 0),
                'average' => $row === null ? null : round((float) $row->score, 2),
            ];
        }

        return $weeks;
    }

    /** The currency the branch sells in, or its city's. */
    private function currencyOf(?Branch $branch): string
    {
        $currency = (string) ($branch?->getAttribute('currency') ?? '');

        return $currency !== '' ? $currency : $this->cities->currency($branch === null ? null : (int) $branch->getAttribute('city_id'));
    }

    /** The branch's clock, or its city's when the branch has none set. */
    private function timezoneOf(?Branch $branch): string
    {
        $zone = (string) ($branch?->getAttribute('timezone') ?? '');

        return $zone !== '' ? $zone : $this->cities->timezone($branch === null ? null : (int) $branch->getAttribute('city_id'));
    }

    /**
     * @param  Builder<Order>  $query
     * @return list<array{date: string, orders: int, delivered: int, revenue_centimes: int}>
     */
    private function daily(Builder $query, Carbon $from, Carbon $to, string $tz, string $currency): array
    {
        $rows = $query
            ->selectRaw("to_char(placed_at at time zone ?, 'YYYY-MM-DD') as day", [$tz])
            ->selectRaw('count(*) as orders')
            ->selectRaw("count(*) filter (where status = 'delivered') as delivered")
            ->selectRaw("coalesce(sum(total_centimes) filter (where status = 'delivered' and coalesce(currency, 'CDF') = ?), 0) as revenue", [$currency])
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $days = [];
        // The calendar dates that were asked for, one row each.
        $last = Carbon::parse($to->toDateString(), $tz);
        for ($day = Carbon::parse($from->toDateString(), $tz); $day->lte($last); $day->addDay()) {
            $key = $day->format('Y-m-d');
            $row = $rows->get($key);
            $days[] = [
                'date' => $key,
                'orders' => (int) ($row->orders ?? 0),
                'delivered' => (int) ($row->delivered ?? 0),
                'revenue_centimes' => (int) ($row->revenue ?? 0),
            ];
        }

        return $days;
    }
}
