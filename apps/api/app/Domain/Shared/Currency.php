<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/**
 * The currencies TastyLife records money in (audit G-40, NF-050).
 *
 * Every amount is an integer of the currency's minor unit (centimes for the
 * franc, cents for the dollar) stored next to its currency code. Widening
 * this list needs a migration that widens every `*_currency_known` rule.
 */
enum Currency: string
{
    case CDF = 'CDF';
    case USD = 'USD';

    /** Digits after the decimal point: 100 minor units make one major unit. */
    public function exponent(): int
    {
        return 2;
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $c): string => $c->value, self::cases());
    }
}
