<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Models\Branch;

/**
 * The discount codes a restaurant row and the Offers screen show (customer
 * app "Deals" section).
 *
 * A port, like StorefrontFees: the restaurant list (Catalogue) asks, the
 * Ordering module's pricing answers (Pricing\StorefrontOfferList), and the
 * container joins the two (AppServiceProvider). Only codes an administrator
 * marked "advertised" are ever returned: a code given to one partner stays
 * private.
 */
interface StorefrontOffers
{
    /**
     * The advertised codes open to orders from each branch now, best first,
     * keyed by branch id.
     *
     * `saving_bps` puts every code on one scale so they can be ranked: a
     * percentage as it is (capped by its ceiling), a fixed amount as its
     * share of a typical bag (orders.offers_reference_basket_centimes).
     *
     * @param  iterable<Branch>  $branches
     * @return array<int, list<array{id: string, code: string, kind: string, percent_bps: int, amount_minor: int, currency: string, min_subtotal_minor: int, max_discount_minor: ?int, first_order_only: bool, ends_at: ?string, saving_bps: int}>>
     */
    public function forBranches(iterable $branches): array;
}
