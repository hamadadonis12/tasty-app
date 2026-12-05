<?php

declare(strict_types=1);

namespace App\Domain\Deliveries;

use DateTimeInterface;

/**
 * The bonuses, penalties and corrections an administrator recorded for a
 * driver, as the driver's earnings screen shows them (tracker RM-49).
 *
 * They are Payments' data (settlement_adjustments) and Fulfilment may not
 * read it, so Fulfilment asks through this and Payments answers it
 * (DriverAdjustmentLedger); the service container joins the two.
 */
interface DriverAdjustments
{
    /**
     * Newest first. Positive amounts are owed to the driver, negative ones
     * are taken back.
     *
     * @return list<array{public_id: string, amount_minor: int, currency: string, reason_code: string, created_at: ?DateTimeInterface}>
     */
    public function since(int $driverId, DateTimeInterface $since): array;
}
