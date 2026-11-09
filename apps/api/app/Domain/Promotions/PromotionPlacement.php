<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

/**
 * Where on Explore a promotion appears.
 */
enum PromotionPlacement: string
{
    case ExploreFeatured = 'explore_featured';
    case ExploreBanner = 'explore_banner';
    case ExploreCollection = 'explore_collection';

    public function label(): string
    {
        return match ($this) {
            self::ExploreFeatured => __('Explore — featured row'),
            self::ExploreBanner => __('Explore — top banner'),
            self::ExploreCollection => __('Explore — collection'),
        };
    }
}
