<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A problem on an order was settled automatically with points (package
 * "After ordering"; Support -> Customers). Handled at once, inside the
 * settling transaction: the loyalty ledger adds the points and says how
 * many in pointsGiven, so the customer can be told. If it cannot, the
 * dispute stays a case for a person.
 */
final class CompensationGranted implements ModuleEvent
{
    /** Set by the loyalty ledger: the points added. */
    public ?int $pointsGiven = null;

    public function __construct(
        public readonly int $customerId,
        public readonly int $orderId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $disputeReference,
    ) {}
}
