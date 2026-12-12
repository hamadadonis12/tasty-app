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

    /**
     * What delivery from this branch to one H3 cell costs, for the fee on a
     * restaurant row (customer app "Browse & menu", plan F3, R2): the
     * delivery fee at that distance, the minimum order, and when the
     * small-order fee starts. The busy-time fee is not in it: it changes
     * by the minute and checkout adds it on its own line.
     *
     * Null amounts when they cannot be worked out; the row then shows no
     * fee rather than a wrong one.
     *
     * @return array{delivery_fee_centimes: ?int, minimum_order_centimes: ?int, small_order_threshold_centimes: ?int, small_order_fee_centimes: ?int}
     */
    public function forDropoff(Branch $branch, string $cell): array;
}
