<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

/**
 * What a restaurant's own offer gives (restaurant portal, "Offers").
 */
enum OfferKind: string
{
    /** A share of the price off, optionally capped. */
    case Percent = 'percent';

    /** A set amount off. */
    case Fixed = 'fixed';

    /** The delivery fee, paid by the restaurant instead of the customer. */
    case FreeDelivery = 'free_delivery';

    /** Buy X, get Y free: the cheapest dishes in each group are free. */
    case BuyXGetY = 'buy_x_get_y';

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $k): string => $k->value, self::cases());
    }
}
