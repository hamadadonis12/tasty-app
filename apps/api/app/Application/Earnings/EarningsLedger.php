<?php

declare(strict_types=1);

namespace App\Application\Earnings;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\Currency;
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
    public function __construct(private readonly PayoutRates $payouts) {}

    public function recordFor(Delivery $delivery): ?DriverEarning
    {
        if ($delivery->driver_id === null) {
            return null;
        }

        $existing = DriverEarning::where('delivery_id', $delivery->id)->where('kind', DriverEarning::DELIVERY)->first();

        if ($existing !== null) {
            $this->recordTip($delivery);

            return $existing;
        }

        $currency = Currency::tryFrom((string) ($delivery->getAttribute('payout_currency') ?? '')) ?? Currency::CDF;
        // The configured base in the payout's own currency, converted at the
        // moment the payout was (G-175, NF-050).
        $base = $this->payouts->base($currency, $delivery->created_at);
        $busyBonus = max(0, min($delivery->payout_centimes, (int) ($delivery->getAttribute('busy_bonus_centimes') ?? 0)));

        try {
            $earning = DriverEarning::create([
                'driver_id' => $delivery->driver_id,
                'delivery_id' => $delivery->id,
                'kind' => DriverEarning::DELIVERY,
                'amount_centimes' => $delivery->payout_centimes,
                // The payout's own currency. It used to copy the order's,
                // labelling a franc amount as dollars on a dollar order
                // (audit NF-050).
                'currency' => $currency->value,
                'breakdown' => [
                    // The same configured base dispatch priced it with (G-175).
                    'base_centimes' => min($delivery->payout_centimes - $busyBonus, $base),
                    'distance_centimes' => max(0, $delivery->payout_centimes - $busyBonus - $base),
                    // The driver's part of the busy-time fee (tracker G-124).
                    'busy_time_centimes' => $busyBonus,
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
                return DriverEarning::where('delivery_id', $delivery->id)->where('kind', DriverEarning::DELIVERY)->first();
            }

            throw $e;
        }

        $this->recordTip($delivery);

        return $earning;
    }

    /**
     * The customer's tip, all of it the driver's (tracker #54).
     *
     * Only for a delivery that was handed over: a failed or cancelled
     * delivery pays the trip, never a tip. In the order's own currency, as
     * the customer gave it. A tip collected in cash at the door is marked so:
     * the driver already holds it, and statements do not pay it again.
     * Written once, guarded by the unique (delivery_id, kind) index.
     */
    public function recordTip(Delivery $delivery): ?DriverEarning
    {
        $order = $delivery->getRelationValue('order') ?? $delivery->order()->first();
        $tip = (int) ($order?->getAttribute('tip_centimes') ?? 0);

        if ($delivery->driver_id === null || $order === null || $tip <= 0 || $delivery->getAttribute('stage') !== DeliveryStage::Delivered) {
            return null;
        }

        $existing = DriverEarning::where('delivery_id', $delivery->id)->where('kind', DriverEarning::TIP)->first();

        if ($existing !== null) {
            return $existing;
        }

        $source = (string) $order->getAttribute('tip_source');
        $paidInCash = $source === 'checkout' && $order->getAttribute('cash_collected_at') !== null;

        try {
            return DriverEarning::create([
                'driver_id' => $delivery->driver_id,
                'delivery_id' => $delivery->id,
                'kind' => DriverEarning::TIP,
                'amount_centimes' => $tip,
                'currency' => (string) ($order->getAttribute('currency') ?? 'CDF'),
                'breakdown' => [
                    'source' => $source,
                    'collected_in_cash' => $paidInCash,
                ],
                'earned_at' => now(),
            ]);
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return DriverEarning::where('delivery_id', $delivery->id)->where('kind', DriverEarning::TIP)->first();
            }

            throw $e;
        }
    }

    /** A driver's earnings in one currency; francs and dollars are never added. */
    public function totalForDriver(int $driverId, ?\DateTimeInterface $since = null, string $currency = 'CDF'): int
    {
        return (int) DriverEarning::where('driver_id', $driverId)
            ->when($since !== null, fn ($q) => $q->where('earned_at', '>=', $since))
            ->where('currency', $currency)
            ->sum('amount_centimes');
    }

    /**
     * A driver's earnings, one total per currency they were paid in.
     *
     * @return array<string, int>
     */
    public function totalsByCurrency(int $driverId, ?\DateTimeInterface $since = null): array
    {
        return DriverEarning::where('driver_id', $driverId)
            ->when($since !== null, fn ($q) => $q->where('earned_at', '>=', $since))
            ->selectRaw('currency, sum(amount_centimes) as total')
            ->groupBy('currency')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row): array => [(string) $row->currency => (int) $row->total])
            ->all();
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        // 23505 is PostgreSQL's unique_violation.
        return ($e->errorInfo[0] ?? null) === '23505';
    }
}
