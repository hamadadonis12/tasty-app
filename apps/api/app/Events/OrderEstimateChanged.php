<?php

declare(strict_types=1);

namespace App\Events;

/**
 * The kitchen said how long an order will take, so its ready time and the
 * customer's arrival window moved (close-out: prep time from the POS or
 * kitchen). Notifications brings the iPhone's Live Activity up to date.
 */
final class OrderEstimateChanged implements ModuleEvent
{
    public function __construct(public readonly int $orderId) {}
}
