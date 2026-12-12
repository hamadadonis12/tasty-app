<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

/**
 * Which dishes an offer applies to.
 */
enum OfferScope: string
{
    case Menu = 'menu';
    case Categories = 'categories';
    case Items = 'items';

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}
