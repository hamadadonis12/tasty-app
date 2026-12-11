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
}
