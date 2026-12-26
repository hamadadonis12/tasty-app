<?php

declare(strict_types=1);

namespace App\Domain\Drivers;

/**
 * Which drivers belong to which fleet partner (docs/fleet/README.md), for
 * modules that act on a fleet's drivers without reading Drivers' tables:
 * Payments, when a fleet takes cash from one of its drivers. Answered by
 * Drivers\Fleets.
 */
interface FleetRoster
{
    /** The driver's internal id when they work for this fleet, else null. */
    public function driverIdIn(int $fleetId, string $driverPublicId): ?int;

    /** A fleet's internal id from its public id, or null. */
    public function fleetIdOf(string $fleetPublicId): ?int;

    /** The fleet a driver works for, or null. */
    public function fleetIdOfDriver(int $driverId): ?int;

    /**
     * A line in the driver's app inbox and a push, titled with their
     * company's name (logistics portal redesign).
     *
     * @param  array<string, string>  $replace
     */
    public function tellDriver(int $driverId, string $message, array $replace, string $type): void;
}
