<?php

declare(strict_types=1);

namespace App\Domain\Menus;

use DateTimeInterface;

/**
 * A branch's most ordered dishes, for the "Popular" section at the top of
 * its menu (HungerStation plan R4).
 *
 * What was ordered is the Ordering module's data (orders, order_items), and
 * the menu (Catalogue) may not read it, so the menu asks through this and
 * Ordering answers it (Orders\OrderedDishes); the service container joins
 * the two.
 */
interface PopularDishes
{
    /**
     * Menu item ids (menu_items.id), most ordered first: in the most orders
     * not cancelled, placed at the branch since $since. Combos are not
     * counted. Empty when nothing was ordered.
     *
     * @return list<int>
     */
    public function mostOrdered(int $branchId, DateTimeInterface $since, int $limit): array;

    /**
     * How many orders not cancelled each dish was in at the branch since
     * $since, by menu item id. Dishes never ordered are absent.
     *
     * @return array<int, int>
     */
    public function orderCounts(int $branchId, DateTimeInterface $since): array;

    /**
     * The option sets customers chose most often for each dish (Home 2027,
     * "quick choices"): by menu item id, up to $perDish sets of menu item
     * modifier ids (sorted), each with the number of orders, most chosen
     * first. Only sets chosen in at least $minimumOrders orders.
     *
     * @return array<int, list<array{modifiers: list<int>, orders: int}>>
     */
    public function quickChoices(int $branchId, DateTimeInterface $since, int $perDish, int $minimumOrders): array;

    /**
     * What customers add with each dish ("Often ordered with", design
     * benchmark Dec 2026): by menu item id, up to $perDish other menu item
     * ids that were in the same orders most often, most first. Only pairs
     * seen in at least $minimumOrders orders.
     *
     * @return array<int, list<int>>
     */
    public function oftenOrderedWith(int $branchId, DateTimeInterface $since, int $perDish, int $minimumOrders): array;
}
