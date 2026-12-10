<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A driver was taken off the road (tracker G-181).
 *
 * Lost approval, or a required document expired. Fulfilment closes the
 * offers they are still being asked about. Dispatched inside the Drivers
 * module's transaction, which holds the driver row.
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class DriverRemovedFromDispatch implements ModuleEvent
{
    public function __construct(
        public readonly int $driverId,
    ) {}
}
