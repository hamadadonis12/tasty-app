<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Models\Branch;

/**
 * The lowest delivery fee and the minimum order a restaurant page shows
 * before checkout (QA TL-029).
 *
 * A port: the menu answer (Catalogue) asks, the Ordering module's pricing
 * answers (Pricing\StorefrontFeeQuote), and the container joins the two
 * (AppServiceProvider). Fees belong to Ordering.
 */
interface StorefrontFees
{
    /**
     * Null amounts when they cannot be worked out (no exchange rate for a
     * fee set in another currency): the page then says nothing rather than
     * a wrong amount; checkout still prices it.
     *
     * @return array{delivery_fee_from_centimes: ?int, minimum_order_centimes: ?int}
     */
    public function for(Branch $branch): array;
}
