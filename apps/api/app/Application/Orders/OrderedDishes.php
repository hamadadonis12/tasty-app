<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Menus\PopularDishes;
use App\Domain\Orders\OrderStatus;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Answers the menu's PopularDishes port (plan R4) from the orders.
 *
 * Ranked by how many orders a dish was in rather than by portions, so one
 * office ordering thirty drinks does not make drinks the most popular dish.
 * Cancelled orders do not count.
 */
final class OrderedDishes implements PopularDishes
{
    public function mostOrdered(int $branchId, DateTimeInterface $since, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.branch_id', $branchId)
            ->where('orders.placed_at', '>=', $since)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->whereNotNull('order_items.menu_item_id')
            ->groupBy('order_items.menu_item_id')
            ->orderByRaw('count(distinct orders.id) desc, sum(order_items.quantity) desc, order_items.menu_item_id asc')
            ->limit($limit)
            ->pluck('order_items.menu_item_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    public function orderCounts(int $branchId, DateTimeInterface $since): array
    {
        $counts = [];
        foreach (DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.branch_id', $branchId)
            ->where('orders.placed_at', '>=', $since)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->whereNotNull('order_items.menu_item_id')
            ->groupBy('order_items.menu_item_id')
            ->selectRaw('order_items.menu_item_id as item, count(distinct orders.id) as orders')
            ->get() as $row) {
            $counts[(int) $row->item] = (int) $row->orders;
        }

        return $counts;
    }

    public function quickChoices(int $branchId, DateTimeInterface $since, int $perDish, int $minimumOrders): array
    {
        if ($perDish < 1) {
            return [];
        }

        // Each order line with its options as one sorted list, then the lists
        // counted per dish.
        $lines = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('order_item_modifiers', 'order_item_modifiers.order_item_id', '=', 'order_items.id')
            ->where('orders.branch_id', $branchId)
            ->where('orders.placed_at', '>=', $since)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->whereNotNull('order_items.menu_item_id')
            ->whereNotNull('order_item_modifiers.menu_item_modifier_id')
            ->groupBy('order_items.id', 'order_items.menu_item_id', 'order_items.order_id')
            ->selectRaw("order_items.menu_item_id as item, order_items.order_id as order_id, string_agg(order_item_modifiers.menu_item_modifier_id::text, ',' order by order_item_modifiers.menu_item_modifier_id) as choice");

        $rows = DB::query()->fromSub($lines, 'lines')
            ->groupBy('item', 'choice')
            ->havingRaw('count(distinct order_id) >= ?', [$minimumOrders])
            ->orderBy('item')
            ->orderByRaw('count(distinct order_id) desc, choice asc')
            ->selectRaw('item, choice, count(distinct order_id) as orders')
            ->get();

        $choices = [];
        foreach ($rows as $row) {
            $item = (int) $row->item;
            if (count($choices[$item] ?? []) >= $perDish) {
                continue;
            }
            $choices[$item][] = [
                'modifiers' => array_map('intval', explode(',', (string) $row->choice)),
                'orders' => (int) $row->orders,
            ];
        }

        return $choices;
    }

    public function oftenOrderedWith(int $branchId, DateTimeInterface $since, int $perDish, int $minimumOrders): array
    {
        if ($perDish < 1) {
            return [];
        }

        // One row per dish per order, so a dish ordered twice in one order
        // counts once.
        $lines = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.branch_id', $branchId)
            ->where('orders.placed_at', '>=', $since)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->whereNotNull('order_items.menu_item_id')
            ->distinct()
            ->select('order_items.order_id', 'order_items.menu_item_id');

        $rows = DB::query()->fromSub($lines, 'a')
            ->joinSub($lines, 'b', fn ($join) => $join->on('a.order_id', '=', 'b.order_id')->on('a.menu_item_id', '<>', 'b.menu_item_id'))
            ->groupBy('a.menu_item_id', 'b.menu_item_id')
            ->havingRaw('count(*) >= ?', [$minimumOrders])
            ->orderBy('a.menu_item_id')
            ->orderByRaw('count(*) desc, b.menu_item_id asc')
            ->selectRaw('a.menu_item_id as item, b.menu_item_id as other, count(*) as orders')
            ->get();

        $with = [];
        foreach ($rows as $row) {
            $item = (int) $row->item;
            if (count($with[$item] ?? []) >= $perDish) {
                continue;
            }
            $with[$item][] = (int) $row->other;
        }

        return $with;
    }
}
