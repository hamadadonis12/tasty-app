<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Models\DispatchOffer;

/**
 * The share of offers a driver accepted (enterprise gaps B2), shown on the
 * driver's home screen.
 *
 * Out of the offers they accepted, declined or let run out over the last
 * `dispatch.acceptance_rate_days` days. An offer another driver took first
 * ("superseded") or still waiting for an answer is not counted: the driver
 * had no say in it. Null when there is nothing to count.
 */
final class AcceptanceRate
{
    /** @return array{rate: ?float, accepted: int, counted: int, days: int} */
    public function forDriver(int $driverId): array
    {
        $days = max(1, (int) config('dispatch.acceptance_rate_days', 7));

        $counts = DispatchOffer::query()
            ->where('driver_id', $driverId)
            ->where('offered_at', '>=', now()->subDays($days))
            ->whereIn('status', ['accepted', 'declined', 'expired'])
            ->selectRaw("count(*) as counted, count(*) filter (where status = 'accepted') as accepted")
            ->first();

        $counted = (int) ($counts?->getAttribute('counted') ?? 0);
        $accepted = (int) ($counts?->getAttribute('accepted') ?? 0);

        return [
            'rate' => $counted > 0 ? round($accepted / $counted * 100, 1) : null,
            'accepted' => $accepted,
            'counted' => $counted,
            'days' => $days,
        ];
    }
}
