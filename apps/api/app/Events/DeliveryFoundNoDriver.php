<?php

declare(strict_types=1);

namespace App\Events;

/**
 * Nobody would carry a ready order for too long (tracker G-181, audit G-134).
 *
 * Dispatch has locked the delivery and checked it is still waiting for a
 * driver; Ordering cancels the order (reason no_driver) if it is still
 * ready. Dispatched inside that transaction, so a driver who accepts at the
 * same moment queues behind it on the delivery row.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class DeliveryFoundNoDriver implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $deliveryId,
    ) {}
}
