<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Drivers\PayoutAccounts;
use App\Application\Settlements\PayoutDestinations;

/**
 * Answers Payments' PayoutDestinations port from the Drivers module (tracker
 * G-121): the account in use, masked.
 */
final class DriverPayoutDestinations implements PayoutDestinations
{
    public function __construct(private readonly PayoutAccounts $accounts) {}

    public function forDriver(int $driverId): ?string
    {
        return $this->accounts->inUse($driverId)?->label;
    }
}
