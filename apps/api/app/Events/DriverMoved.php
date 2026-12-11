<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A driver's position moved: a location fix became their current position
 * (Drivers → Fulfilment; HungerStation plan D1).
 *
 * Sent after the fix is saved, never for one refused as too old, from the
 * future, mocked or an implausible jump. Fulfilment checks whether the
 * delivery the driver is carrying is now close to its drop-off
 * (Deliveries/DriverApproach).
 */
final class DriverMoved implements ModuleEvent
{
    public function __construct(
        public readonly int $driverId,
        public readonly float $lat,
        public readonly float $lng,
    ) {}
}
