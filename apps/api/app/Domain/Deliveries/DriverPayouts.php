<?php

declare(strict_types=1);

namespace App\Domain\Deliveries;

/**
 * When a driver is next paid (enterprise gaps B2).
 *
 * The driver app shows it with the earnings; Payments makes the statements
 * and knows the calendar. Fulfilment may not call Payments, so it goes
 * through this, joined in the service container, as with DriverCash.
 */
interface DriverPayouts
{
    /**
     * The next statement for this driver and the last one not paid yet.
     *
     * @return array{schedule: string, next_statement_at: string, covers_from: string, covers_to: string, paid_within_days: ?int, waiting: ?array{number: string, net_minor: int, currency: string, period_end: string}}
     */
    public function nextFor(int $driverId, ?int $cityId): array;
}
