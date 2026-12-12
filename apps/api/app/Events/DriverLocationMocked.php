<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A driver's phone sent a position it says was made up: by a mock-location
 * app (Android, "android_mock") or marked simulated by iOS ("ios_simulated")
 * (Drivers -> Risk, enterprise gaps B4). The position is never used; enough
 * of them raise a flag on the driver.
 */
final class DriverLocationMocked implements ModuleEvent
{
    public function __construct(
        public readonly int $driverId,
        public readonly int $userId,
        public readonly string $source,
    ) {}
}
