<?php

declare(strict_types=1);

namespace App\Events;

/**
 * The driver collected an order's food (tracker G-181).
 *
 * Ordering moves the order to picked up. Dispatched inside the stage
 * change's transaction, which holds the delivery row.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class DeliveryPickedUp implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
    ) {}
}
