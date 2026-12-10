<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A driver was suspended or rejected (tracker G-181, audit NF-040).
 *
 * Fulfilment gives the deliveries they hold back to dispatch, or flags the
 * ones whose food they already carry. Dispatched inside the KYC decision's
 * transaction, which holds the driver row (the known lock pair in
 * docs/architecture/locking.md).
 *
 * One module telling another, in-process (docs/architecture/service-
 * boundaries.md): it carries ids and plain values only, the shape the event
 * will keep when the listener's module moves out.
 */
final class DriverLostApproval implements ModuleEvent
{
    public function __construct(
        public readonly int $driverId,
        public readonly int $actorUserId,
        public readonly ?string $reason,
    ) {}
}
