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
}
