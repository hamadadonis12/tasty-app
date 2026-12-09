<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Cities\CityDirectory;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a branch owner sees when they open the portal.
 *
 * Moved out of the controller, which had grown its queries and its alert
 * rules inline: reporting is the kind of code that gets copied into a second
 * report and then disagrees with the first.
 */
final class BranchDashboard
{
    private const LIVE_STATUSES = ['placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up'];

    /**
     * @param  Collection<int, Branch>  $branches
     */
    public function for(Collection $branches): array
    {
        $branchIds = $branches->pluck('id');

        /*
         * "Today" in the branch's own zone.
         *
         * Midnight UTC is one in the morning in Kinshasa, so an order delivered
         * at half past midnight local time was counted as yesterday's revenue
         * on a report that says "today". For the combined view the first
         * branch's zone is used: mixing zones in one "today" has no single
         * right answer. A branch with no zone of its own keeps its city's.
         */
        $first = $branches->first();
        $zone = (string) ($first?->timezone ?: app(CityDirectory::class)->timezone($first === null ? null : (int) $first->city_id));
        $today = now($zone)->startOfDay()->utc();

        $delivered = Order::whereIn('branch_id', $branchIds)
            ->where('status', OrderStatus::Delivered)
            ->where('delivered_at', '>=', $today);

        return [
            // An order still waiting for its mobile-money payment is not the
            // restaurant's yet (tracker RM-21).
            'live_orders' => Order::whereIn('branch_id', $branchIds)->visibleToRestaurant()->whereIn('status', self::LIVE_STATUSES)->count(),
            'orders_by_status' => Order::query()
                ->whereIn('branch_id', $branchIds)
                ->visibleToRestaurant()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status'),
            // Francs only; other currencies are listed apart (audit NF-127).
            'revenue_today_centimes' => (int) (clone $delivered)->where(fn ($q) => $q->where('currency', 'CDF')->orWhereNull('currency'))->sum('total_centimes'),
            'revenue_today_by_currency' => (clone $delivered)
                ->selectRaw("coalesce(currency, 'CDF') as cur, coalesce(sum(total_centimes), 0) as revenue")
                ->groupBy('cur')
                ->toBase()
                ->pluck('revenue', 'cur')
                ->map(fn ($v): int => (int) $v)
                ->all(),
            'delivered_today' => (clone $delivered)->count(),
            'cancelled_today' => Order::whereIn('branch_id', $branchIds)
                ->where('status', OrderStatus::Cancelled)
                ->where('cancelled_at', '>=', $today)->count(),
            'alerts' => $this->alerts($branchIds),
        ];
    }

    /**
     * Things the branch should look at now.
     *
     * Plural forms come from the translation files rather than from "order(s)",
     * which reads badly in English and cannot be translated at all: French,
     * Lingala and Kikongo each pluralise differently.
     */
    private function alerts(Collection $branchIds): array
    {
        $alerts = [];

        // Counted from when the restaurant could see it: a mobile-money order
        // from when it was paid (tracker RM-21), an order for later from when
        // it was released to the kitchen (G-124).
        $stale = Order::whereIn('branch_id', $branchIds)
            ->visibleToRestaurant()
            ->where('status', OrderStatus::Placed)
            ->whereRaw('coalesce(released_at, paid_at, placed_at) < ?', [now()->subMinutes(10)])
            ->count();

        if ($stale > 0) {
            $alerts[] = ['type' => 'unaccepted_orders', 'count' => $stale, 'message' => trans_choice(
                ':count order placed more than 10 minutes ago and not yet accepted.|:count orders placed more than 10 minutes ago and not yet accepted.',
                $stale,
            )];
        }

        $lowStock = DB::table('branch_menu_items')
            ->whereIn('branch_id', $branchIds)
            ->whereNotNull('stock_count')
            ->whereNotNull('low_stock_threshold')
            ->whereColumn('stock_count', '<=', 'low_stock_threshold')
            ->count();

        if ($lowStock > 0) {
            $alerts[] = ['type' => 'low_stock', 'count' => $lowStock, 'message' => trans_choice(
                ':count item at or below its low-stock threshold.|:count items at or below their low-stock threshold.',
                $lowStock,
            )];
        }

        $waiting = Order::whereIn('branch_id', $branchIds)
            ->where('status', OrderStatus::Ready)
            ->where('ready_at', '<', now()->subMinutes(15))
            ->count();

        if ($waiting > 0) {
            $alerts[] = ['type' => 'awaiting_driver', 'count' => $waiting, 'message' => trans_choice(
                ':count order ready for more than 15 minutes without a driver.|:count orders ready for more than 15 minutes without a driver.',
                $waiting,
            )];
        }

        return $alerts;
    }
}
