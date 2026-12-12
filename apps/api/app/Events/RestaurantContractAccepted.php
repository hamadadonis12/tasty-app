<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A restaurant's owner accepted a version of the TastyLife contract
 * (close-out A5). It states the commission rate agreed; Payments makes the
 * commission rule settlements use say the same (Settlements\Commission).
 */
final class RestaurantContractAccepted implements ModuleEvent
{
    public function __construct(
        public readonly int $restaurantId,
        public readonly string $version,
        public readonly int $commissionBps,
    ) {}
}
