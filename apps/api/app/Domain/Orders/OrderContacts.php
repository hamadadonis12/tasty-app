<?php

declare(strict_types=1);

namespace App\Domain\Orders;

/**
 * The order facts the restaurant's chat and calls work from (Fulfilment),
 * answered by Ordering, which owns orders (docs/architecture/
 * service-boundaries.md). The service container joins the two.
 */
interface OrderContacts
{
    public function byPublicId(string $publicId): ?OrderContactFacts;

    public function byId(int $id): ?OrderContactFacts;

    /** One of this customer account's own orders; null for anyone else's. */
    public function ofCustomerUser(int $userId, string $publicId): ?OrderContactFacts;
}
