<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

/**
 * Where a promoted banner appears in the customer app.
 */
enum AdPlacement: string
{
    // The swipeable banners at the top of Home.
    case HomeCarousel = 'home_carousel';
    // The "Picked for you" row: restaurants, each marked "Ad".
    case PickedForYou = 'picked_for_you';
    // One card on the order tracking screen while an order is on its way,
    // marked "Ad" (design benchmark, Dec 2026).
    case OrderTracking = 'order_tracking';

    public function label(): string
    {
        return match ($this) {
            self::HomeCarousel => __('Home — top carousel'),
            self::PickedForYou => __('Home — "Picked for you" row'),
            self::OrderTracking => __('Order tracking — one card under the order'),
        };
    }
}
