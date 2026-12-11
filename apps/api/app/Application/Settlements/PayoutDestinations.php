<?php

declare(strict_types=1);

namespace App\Application\Settlements;

/**
 * Where a driver's statement is paid (tracker G-121).
 *
 * Payments writes and pays statements but does not own drivers' payout
 * accounts and may not read them (docs/architecture/service-boundaries.md).
 * So it asks through this port; Reporting, which may read every module,
 * answers from the Drivers module (Reporting\DriverPayoutDestinations, bound
 * in AppServiceProvider).
 */
interface PayoutDestinations
{
    /**
     * The masked account a payout to this driver goes to now ("M-Pesa •••
     * 4521"): verified and past its 24-hour hold. Null when there is none.
     */
    public function forDriver(int $driverId): ?string;
}
