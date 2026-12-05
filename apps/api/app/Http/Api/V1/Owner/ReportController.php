<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class ReportController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(private readonly RestaurantAccess $access) {}

    /**
     * Single-branch or combined reporting.
     *
     * Combined is explicitly read-only, and is the only place "all" is a valid
     * scope - every writable endpoint refuses it.
     */
    public function __invoke(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        if (! $request->user()->hasPermissionTo(Permission::OwnerReportView->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $branchIds = $branch === 'all'
            ? $this->access->branchesFor($this->user($request))->pluck('id')
            : collect([$this->branchFor($request, $branch)->id]);

        $from = isset($validated['from']) ? now()->parse($validated['from'])->startOfDay() : now()->subDays(30)->startOfDay();
        $to = isset($validated['to']) ? now()->parse($validated['to'])->endOfDay() : now()->endOfDay();

        // A year at most (audit NF-009): a range of decades built a row per
        // day and could take the server down.
        if ($from->diffInDays($to) > 366) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'to' => [__('Choose a period of one year or less.')],
            ]);
        }

        // A mobile-money order that was never paid never reached the
        // restaurant, so it is not in its figures either (tracker RM-21).
        $base = Order::whereIn('branch_id', $branchIds)->visibleToRestaurant()->whereBetween('placed_at', [$from, $to]);

        $delivered = (clone $base)->where('status', OrderStatus::Delivered);
        $deliveredCount = (clone $delivered)->count();

        /*
         * Francs and dollars are never added together (audit NF-127): a
         * branch taking both showed a meaningless total, labelled FC. The
         * headline figures are in francs; every currency is listed apart.
         */
        $byCurrency = (clone $delivered)
            ->selectRaw("coalesce(currency, 'CDF') as cur, count(*) as orders, coalesce(sum(total_centimes), 0) as revenue")
            ->groupBy('cur')
            ->toBase()
            ->get()
            ->keyBy('cur');
        $revenue = (int) ($byCurrency->get('CDF')->revenue ?? 0);
        $francOrders = (int) ($byCurrency->get('CDF')->orders ?? 0);

        return ApiResponse::data([
            'scope' => $branch,
            'read_only' => $branch === 'all',
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),

            'orders_placed' => (clone $base)->count(),
            'orders_delivered' => $deliveredCount,
            'orders_cancelled' => (clone $base)->where('status', OrderStatus::Cancelled)->count(),
            'revenue_centimes' => $revenue,
            'currency' => 'CDF',
            'revenue_by_currency' => $byCurrency
                ->map(fn ($row): int => (int) $row->revenue)
                ->sortKeys()
                ->all(),

            // Guarded, because an empty period is a real and common case and
            // an average over zero orders is not a number. Francs only.
            'average_order_centimes' => $francOrders > 0 ? (int) round($revenue / $francOrders) : 0,

            'by_branch' => (clone $base)
                ->join('branches', 'orders.branch_id', '=', 'branches.id')
                // Delivered francs only: cancelled orders and dollars used to be
                // counted as revenue here.
                // Grouped by the branch itself, not its name: two branches both
                // called "Gombe" used to be added together (audit G-176).
                ->selectRaw("branches.id, branches.public_id, branches.name, count(*) as orders, coalesce(sum(orders.total_centimes) filter (where orders.status = 'delivered' and coalesce(orders.currency, 'CDF') = 'CDF'), 0) as revenue")
                ->groupBy('branches.id', 'branches.public_id', 'branches.name')
                ->orderBy('branches.name')
                ->orderBy('branches.id')
                ->get()
                ->map(fn ($row): array => [
                    'branch_id' => $row->public_id,
                    'branch' => $row->name,
                    'orders' => (int) $row->orders,
                    'revenue_centimes' => (int) $row->revenue,
                ])->all(),

            /*
             * One row per day of the period, on Kinshasa's calendar, with the
             * empty days filled in - a chart that skips a quiet Tuesday draws
             * a trend that never happened.
             */
            'daily' => $this->daily(clone $base, $from, $to),

            // Best sellers by quantity, delivered orders only.
            'top_items' => OrderItem::query()
                ->whereIn('order_id', (clone $delivered)->select('id'))
                ->selectRaw('name, sum(quantity) as quantity, sum(line_total_centimes) as revenue')
                ->groupBy('name')
                ->orderByDesc('quantity')
                ->orderBy('name')
                ->limit(5)
                ->toBase()
                ->get()
                ->map(fn ($row): array => [
                    'name' => $row->name,
                    'quantity' => (int) $row->quantity,
                    'revenue_centimes' => (int) $row->revenue,
                ])->all(),

            'cancellations' => (clone $base)->where('status', OrderStatus::Cancelled)
                // Grouped by the fixed code, so "out of stock" typed five ways
                // is one line, in the reader's language (audit NF-026).
                ->select('cancellation_code', DB::raw('count(*) as total'))
                ->groupBy('cancellation_code')
                ->get()
                ->map(fn ($row): array => [
                    'code' => $row->cancellation_code,
                    'reason' => CancellationReason::tryFrom((string) $row->cancellation_code)?->message() ?? __('Not recorded'),
                    'count' => (int) $row->total,
                ])->all(),
        ]);
    }

    /**
     * @param  Builder<Order>  $query
     * @return list<array{date: string, orders: int, delivered: int, revenue_centimes: int}>
     */
    private function daily(Builder $query, Carbon $from, Carbon $to): array
    {
        $tz = 'Africa/Kinshasa';

        $rows = $query
            ->selectRaw("to_char(placed_at at time zone '{$tz}', 'YYYY-MM-DD') as day")
            ->selectRaw('count(*) as orders')
            ->selectRaw("count(*) filter (where status = 'delivered') as delivered")
            ->selectRaw("coalesce(sum(total_centimes) filter (where status = 'delivered' and coalesce(currency, 'CDF') = 'CDF'), 0) as revenue")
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
