<?php

declare(strict_types=1);

namespace App\Domain\Ratings;

/**
 * How a review shows who wrote it (HungerStation plan R6): a first name and
 * the initial of the last name, "Amani K.".
 *
 * Names are the Customers module's data, and the ratings (Catalogue) may not
 * read them, so the ratings ask through this and Customers answers it
 * (Customers\ReviewerShortNames); the service container joins the two.
 * Never a full name, a phone number or an id.
 */
interface ReviewerNames
{
    /**
     * Keyed by customer id (customers.id). Null for a customer with no
     * usable first name - a deleted account, or a name that looks like a
     * phone number or an email - who is then shown without a name.
     *
     * @param  list<int>  $customerIds
     * @return array<int, ?string>
     */
    public function shortNames(array $customerIds): array;
}
