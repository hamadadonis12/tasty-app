<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A customer reported more problems in a short time than the automatic
 * rules allow (package "After ordering"; Support -> Risk). The risk team
 * gets a flag to review; nothing is blocked by it on its own.
 */
final class RepeatedClaimsSeen implements ModuleEvent
{
    public function __construct(
        public readonly int $customerId,
        public readonly int $orderId,
        public readonly int $claims,
        public readonly int $windowDays,
    ) {}
}
