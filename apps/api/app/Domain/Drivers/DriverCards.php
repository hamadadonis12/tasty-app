<?php

declare(strict_types=1);

namespace App\Domain\Drivers;

/**
 * The Drivers module's answer to "who is bringing this order?" for other
 * modules that may not call it (docs/architecture/service-boundaries.md,
 * "Ports"). Notifications asks it for the Live Activity and the order push;
 * Drivers answers it (App\Application\Drivers\CustomerFacingDrivers) and the
 * service container joins the two.
 */
interface DriverCards
{
    /** What the customer may see of this driver, or null for an unknown driver. */
    public function forCustomer(int $driverId): ?DriverCard;
}
