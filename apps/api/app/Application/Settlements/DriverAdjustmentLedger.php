<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Domain\Deliveries\DriverAdjustments;
use App\Models\SettlementAdjustment;
use DateTimeInterface;

/**
 * Payments' answer to the driver earnings screen: a driver's adjustments
 * since a moment, read from Payments' own table (tracker RM-49, audit N-09).
 */
final class DriverAdjustmentLedger implements DriverAdjustments
{
    public function since(int $driverId, DateTimeInterface $since): array
    {
        return SettlementAdjustment::where('party_type', 'driver')
            ->where('driver_id', $driverId)
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SettlementAdjustment $a): array => [
                'public_id' => (string) $a->getAttribute('public_id'),
                'amount_minor' => (int) $a->getAttribute('amount_minor'),
                'currency' => (string) $a->getAttribute('currency'),
                'reason_code' => (string) $a->getAttribute('reason_code'),
                'created_at' => $a->getAttribute('created_at'),
            ])
            ->values()
            ->all();
    }
}
