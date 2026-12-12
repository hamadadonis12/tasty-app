<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Domain\Promotions\RestaurantDiscountCode;
use App\Domain\Promotions\RestaurantDiscountCodes;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Money;
use App\Models\DiscountCode;
use DateTimeImmutable;

/**
 * Answers the storefront's RestaurantDiscountCodes port (plan F4) from the
 * discount codes.
 *
 * The same limits DiscountCodes::quote checks for everyone (switched on,
 * started, not ended, not used up), so a code is only offered while it can
 * still be used. The limits that depend on who asks - one use per customer,
 * a first order - are not checked here: they travel with the code and the
 * offer says them.
 *
 * Only codes staff chose to show to customers (`advertised`) are offered: a
 * code handed to a few people, or to one customer, never becomes a label
 * everyone sees.
 */
final class LiveRestaurantCodes implements RestaurantDiscountCodes
{
    public function usableNow(array $restaurantIds): array
    {
        if ($restaurantIds === []) {
            return [];
        }

        $found = [];

        DiscountCode::query()
            ->whereIn('restaurant_id', $restaurantIds)
            ->where('active', true)
            ->where('advertised', true)
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('max_uses_total')->orWhereColumn('uses_count', '<', 'max_uses_total'))
            ->orderByDesc('id')
            ->get()
            ->each(function (DiscountCode $code) use (&$found): void {
                $currency = Currency::from((string) $code->getAttribute('currency'));
                $minimum = (int) $code->getAttribute('min_subtotal_minor');
                $cap = $code->getAttribute('max_discount_minor');
                $endsAt = $code->getAttribute('ends_at');
                $cityId = $code->getAttribute('city_id');
                $percent = $code->getAttribute('kind') === 'percent';

                $found[(int) $code->getAttribute('restaurant_id')][] = new RestaurantDiscountCode(
                    code: (string) $code->getAttribute('code'),
                    kind: $percent ? 'percent' : 'fixed',
                    percentBps: $percent ? (int) $code->getAttribute('percent_bps') : 0,
                    amount: $percent ? null : Money::of((int) $code->getAttribute('amount_minor'), $currency),
                    minimumSubtotal: $minimum > 0 ? Money::of($minimum, $currency) : null,
                    cap: $percent && $cap !== null ? Money::of((int) $cap, $currency) : null,
                    endsAt: $endsAt instanceof \DateTimeInterface ? DateTimeImmutable::createFromInterface($endsAt) : null,
                    firstOrderOnly: (bool) $code->getAttribute('first_order_only'),
                    usesPerCustomer: max(1, (int) $code->getAttribute('max_uses_per_customer')),
                    limitedUses: $code->getAttribute('max_uses_total') !== null,
                    cityId: $cityId === null ? null : (int) $cityId,
                    id: (string) $code->getAttribute('public_id'),
                );
            });

        return $found;
    }
}
