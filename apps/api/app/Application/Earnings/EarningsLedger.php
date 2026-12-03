<?php

declare(strict_types=1);

namespace App\Application\Earnings;

use App\Models\Delivery;
use App\Models\DriverEarning;
use Illuminate\Database\QueryException;

/**
 * The driver earnings ledger.
 *
 * "Earnings are created exactly once" is enforced by a unique index on
 * driver_earnings.delivery_id, not by the check below. The check is a
 * courtesy that avoids a pointless insert; the index is what makes the
 * guarantee true when two completions arrive at the same moment and both
 * pass their check before either writes.
 */
final class EarningsLedger
{
    public function recordFor(Delivery $delivery): ?DriverEarning
    {
        if ($delivery->driver_id === null) {
            return null;
        }

        $existing = DriverEarning::where('delivery_id', $delivery->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DriverEarning::create([
                'driver_id' => $delivery->driver_id,
                'delivery_id' => $delivery->id,
                'amount_centimes' => $delivery->payout_centimes,
                // The payout's own currency. It used to copy the order's,
                // labelling a franc amount as dollars on a dollar order
                // (audit NF-050).
                'currency' => $delivery->getAttribute('payout_currency') ?? 'CDF',
                'breakdown' => [
                    // The same configured base dispatch priced it with (G-175).
                    'base_centimes' => min($delivery->payout_centimes, (int) config('dispatch.payout.base_centimes')),
                    'distance_centimes' => max(0, $delivery->payout_centimes - (int) config('dispatch.payout.base_centimes')),
                    'dropoff_grid_distance' => $delivery->dropoff_grid_distance,
                ],
                'earned_at' => now(),
            ]);
        } catch (QueryException $e) {
            /*
             * Lost the race to another completion of the same delivery. The
             * unique index did its job; return the row that won rather than
             * failing a request that asked for something already true.
             */
            if ($this->isUniqueViolation($e)) {
                return DriverEarning::where('delivery_id', $delivery->id)->first();
            }

            throw $e;
        }
    }

    public function totalForDriver(int $driverId, ?\DateTimeInterface $since = null): int
    {
        return (int) DriverEarning::where('driver_id', $driverId)
            ->when($since !== null, fn ($q) => $q->where('earned_at', '>=', $since))
            ->sum('amount_centimes');
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        // 23505 is PostgreSQL's unique_violation.
        return ($e->errorInfo[0] ?? null) === '23505';
    }
}
