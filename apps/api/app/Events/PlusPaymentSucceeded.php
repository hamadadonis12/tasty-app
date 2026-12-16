<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A membership payment was confirmed by the provider (Payments -> Customers,
 * docs/ops/tastylife-plus.md). Dispatched inside the payment's transaction:
 * the membership starts or renews with it, or neither happens.
 */
final class PlusPaymentSucceeded implements ModuleEvent
{
    public function __construct(
        public readonly int $subscriptionId,
        public readonly int $amountMinor,
        public readonly string $currency,
    ) {}
}
