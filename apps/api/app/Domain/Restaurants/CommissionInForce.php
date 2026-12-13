<?php

declare(strict_types=1);

namespace App\Domain\Restaurants;

/**
 * Whether a restaurant has a commission rule in force (QA S2).
 *
 * Commission rules are Payments' data (commission_rules) and Catalogue may
 * not read them, so Catalogue - which decides when a restaurant goes live -
 * asks through this, and Payments answers it (Settlements\CommissionCoverage);
 * the service container joins the two. A restaurant live without one earns
 * TastyLife nothing on any order: on staging every restaurant was, "0 FC on
 * 52 438 750 FC of food".
 */
interface CommissionInForce
{
    /** A rule (from finance or an accepted contract) applies to orders placed now. */
    public function has(int $restaurantId): bool;

    /**
     * Every restaurant with a rule that applies now.
     *
     * @return list<int>
     */
    public function restaurantIds(): array;
}
