<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

/**
 * The live discount codes tied to restaurants, for the offer labels on the
 * restaurant list and the menu (HungerStation plan F4).
 *
 * The codes are the Customers module's data (Growth: discount_codes), and
 * the storefront (Catalogue) may not read it, so the storefront asks
 * through this and Growth answers it (Growth\LiveRestaurantCodes); the
 * service container joins the two.
 */
interface RestaurantDiscountCodes
{
    /**
     * The codes tied to each of these restaurants (restaurants.id) that a
     * customer could use now: switched on, started, not ended and not used
     * up. A code tied to no restaurant works everywhere, so it is not one
     * restaurant's offer and is left out. A restaurant with none is
     * absent. Newest first.
     *
     * @param  list<int>  $restaurantIds
     * @return array<int, list<RestaurantDiscountCode>>
     */
    public function usableNow(array $restaurantIds): array;
}
