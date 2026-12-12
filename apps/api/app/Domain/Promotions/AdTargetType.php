<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

/**
 * What a tap on a promoted banner opens.
 */
enum AdTargetType: string
{
    case Restaurant = 'restaurant';
    case Dish = 'dish';
    case Cuisine = 'cuisine';
    case PromoCode = 'promo_code';
    // A screen of the app itself, never a web page (AdBanners::APP_PATHS).
    case AppLink = 'app_link';

    public function label(): string
    {
        return match ($this) {
            self::Restaurant => __('Restaurant'),
            self::Dish => __('Dish'),
            self::Cuisine => __('Cuisine'),
            self::PromoCode => __('Promo code'),
            self::AppLink => __('Screen in the app'),
        };
    }
}
