<?php

declare(strict_types=1);

namespace App\Events;

/**
 * An order's food reached the customer (tracker G-181).
 *
 * Ordering moves the order to delivered, and the customer's loyalty points
 * and any referral reward are written with it. Dispatched inside the stage
 * change's transaction, which holds the delivery row.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class DeliveryDelivered implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
    ) {}
}
