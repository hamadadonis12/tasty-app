<?php

declare(strict_types=1);

namespace App\Events;

/**
 * An administrator cancelled a delivery (tracker G-181).
 *
 * The order goes with it (audit G-133): Ordering cancels it with the same
 * person and reason. Dispatched inside the delivery's cancellation
 * transaction, which holds the delivery row.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class DeliveryCancelledByOperations implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $actorUserId,
        public readonly string $reason,
    ) {}
}
