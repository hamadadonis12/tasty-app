<?php

declare(strict_types=1);

namespace App\Events;

/**
 * An order is about to be cancelled (tracker G-97).
 *
 * Dispatched inside the cancellation's transaction, before the order row is
 * locked, so Fulfilment can lock the order's live delivery rows first. That
 * keeps the one lock order every path follows (docs/architecture/locking.md):
 * delivery rows, then the order. Listeners only lock; they change nothing.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class OrderCancelling implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
    ) {}
}
