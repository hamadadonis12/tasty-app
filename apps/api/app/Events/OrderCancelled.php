<?php

declare(strict_types=1);

namespace App\Events;

/**
 * An order was cancelled (tracker G-97, G-181).
 *
 * Dispatched inside the cancellation's transaction, after the order row and
 * its history are written. Fulfilment closes the order's delivery and frees
 * its driver; Payments stops a waiting payment or flags a paid one for a
 * refund. Running in the same transaction means a listener that fails rolls
 * the whole cancellation back, exactly as the direct calls did.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class OrderCancelled implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
        public readonly ?int $actorUserId,
        public readonly ?string $reason,
    ) {}
}
