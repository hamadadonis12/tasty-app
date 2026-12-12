<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

use App\Domain\Shared\Money;
use DateTimeImmutable;

/**
 * A discount code tied to one restaurant that a customer could use now, as
 * plain values (HungerStation plan F4): what it takes off and on what
 * conditions. Nothing about who used it.
 */
final readonly class RestaurantDiscountCode
{
    /**
     * @param  'percent'|'fixed'  $kind
     * @param  int  $percentBps  for a percent code: 2000 is 20 %
     * @param  Money|null  $amount  for a fixed code: what it takes off
     * @param  Money|null  $minimumSubtotal  the food total it needs, or null for none
     * @param  Money|null  $cap  the most a percent code takes off, or null for no cap
     * @param  int|null  $cityId  null: every city
     */
    public function __construct(
        public string $code,
        public string $kind,
        public int $percentBps,
        public ?Money $amount,
        public ?Money $minimumSubtotal,
        public ?Money $cap,
        public ?DateTimeImmutable $endsAt,
        public bool $firstOrderOnly,
        public int $usesPerCustomer,
        public bool $limitedUses,
        public ?int $cityId,
        // The code's public id, for the app's Offers screen (close-out).
        public ?string $id = null,
    ) {}
}
