<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A driver accepted the delivery of an order (tracker G-181).
 *
 * Ordering moves the order to dispatched. Dispatched inside the
 * acceptance's transaction, which already holds the delivery row, so the
 * lock order stays delivery, then order.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class DeliveryAssigned implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
    ) {}
}
