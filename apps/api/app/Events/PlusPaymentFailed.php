<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A membership payment failed or was refused (Payments -> Customers). A
 * first payment ends the request; a renewal keeps the membership until its
 * grace days are over.
 */
final class PlusPaymentFailed implements ModuleEvent
{
    public function __construct(
        public readonly int $subscriptionId,
        public readonly ?string $reason,
    ) {}
}
