<?php

declare(strict_types=1);

namespace App\Domain\Deliveries;

/**
 * The cash a driver holds for TastyLife (review F4).
 *
 * Fulfilment knows when a driver takes cash at the door and shows the driver
 * what they hold; Payments keeps the ledger (driver_cash_entries) and sets
 * it against the driver's statements. Fulfilment may not call Payments, so
 * it goes through this and the service container joins the two, as with
 * DriverAdjustments.
 */
interface DriverCash
{
    /** Cash taken at the door for an order. Recorded once per order. */
    public function collected(int $driverId, int $orderId, int $amountMinor, string $currency): void;

    /**
     * What the driver holds now, per currency, only currencies with a
     * balance.
     *
     * @return array<string, int> currency => minor units
     */
    public function heldBy(int $driverId): array;

    /**
     * The driver's latest hand-ins, to TastyLife or to their delivery
     * company, newest first, so the app shows each one was recorded.
     *
     * @return list<array{to: string, amount_minor: int, currency: string, at: ?string}>
     */
    public function recentHandIns(int $driverId, int $limit = 5): array;
}
