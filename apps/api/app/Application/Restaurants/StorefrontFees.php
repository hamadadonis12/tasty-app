<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Models\Branch;

/**
 * The delivery fees a restaurant row and a restaurant page show before
 * checkout (QA TL-029; HungerStation plan F3, R2).
 *
 * A port: the menu and the restaurant list (Catalogue) ask, the Ordering
 * module's pricing answers (Pricing\StorefrontFeeQuote), and the container
 * joins the two (AppServiceProvider). Fees belong to Ordering.
 */
interface StorefrontFees
{
    /**
     * The lowest delivery fee (next door) and the minimum order.
     *
     * Null amounts when they cannot be worked out (no exchange rate for a
     * fee set in another currency): the page then says nothing rather than
     * a wrong amount; checkout still prices it.
     *
     * @return array{delivery_fee_from_centimes: ?int, minimum_order_centimes: ?int}
     */
    public function for(Branch $branch): array;

    /**
     * What delivery from each branch to one drop-off costs, priced as the
     * cart quote (`cart/validate`) prices it for an address in that H3 cell:
     * the same rule, the same distance in rings, the same currency.
     *
     * - delivery_fee_centimes: the quote's delivery_fee_centimes. The
     *   busy-time fee is not in it: checkout shows that as its own line, and
     *   only while it applies.
     * - free_delivery_over_centimes: the subtotal from which delivery is
     *   free. The fee rules have no such amount today, so it is null.
     * - small_order_threshold_centimes: below this subtotal the quote adds a
     *   small-order fee; null when no small-order fee applies.
     *
     * Null amounts when they cannot be worked out, as for() above. Keyed
     * by branch id.
     *
     * @param  iterable<Branch>  $branches
     * @return array<int, array{delivery_fee_centimes: ?int, free_delivery_over_centimes: ?int, small_order_threshold_centimes: ?int}>
     */
    public function toCell(iterable $branches, string $dropoffCell): array;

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
