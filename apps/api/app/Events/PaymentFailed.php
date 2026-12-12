<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A payment for an order failed: the customer declined, had no funds, or the
 * provider refused it (Payments -> Risk, enterprise gaps B4). Counted by the
 * "failed payments" velocity rules against the phone the order came from.
 */
final class PaymentFailed implements ModuleEvent
{
    public function __construct(
        public readonly int $paymentId,
        public readonly int $orderId,
    ) {}
}
