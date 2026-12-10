<?php

declare(strict_types=1);

namespace App\Events;

/**
 * Operations closed a failed delivery (tracker G-181, audit G-131).
 *
 * Ordering cancels the order with the outcome as its reason (food returned
 * or discarded). Dispatched inside the resolution's transaction.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class FailedDeliveryResolved implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $actorUserId,
        public readonly string $reason,
    ) {}
}
