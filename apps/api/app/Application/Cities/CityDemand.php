<?php

declare(strict_types=1);

namespace App\Application\Cities;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * How busy each city is right now: orders waiting for a driver and drivers
 * online (tracker G-124, #59).
 *
 * Measured once a minute by dispatch (`dispatch:measure-demand`), which owns
 * those numbers, and read by pricing for the busy-time fee. Kept in the
 * cache rather than counted at checkout, so pricing a cart never runs the
 * dispatch queries and pricing never reaches into dispatch's tables.
 *
 * A reading older than `max_age_seconds` is treated as no reading: a
 * scheduler that stopped must not leave a city "busy" for hours.
 */
final class CityDemand
{
    private const KEY = 'city-demand:';

    public function record(int $cityId, int $waitingOrders, int $onlineDrivers): void
    {
        Cache::put(self::KEY.$cityId, [
            'waiting' => max(0, $waitingOrders),
            'online' => max(0, $onlineDrivers),
            'measured_at' => now()->toIso8601String(),
        ], now()->addSeconds(self::maxAge() * 2));
    }

    /** @return array{waiting: int, online: int, measured_at: string}|null */
    public function latest(int $cityId): ?array
    {
        $reading = Cache::get(self::KEY.$cityId);

        if (! is_array($reading) || ! isset($reading['measured_at'])) {
            return null;
        }

        if (Carbon::parse((string) $reading['measured_at'])->lt(now()->subSeconds(self::maxAge()))) {
            return null;
        }

        return [
            'waiting' => (int) $reading['waiting'],
            'online' => (int) $reading['online'],
            'measured_at' => (string) $reading['measured_at'],
        ];
    }

    public function forget(int $cityId): void
    {
        Cache::forget(self::KEY.$cityId);
    }

    private static function maxAge(): int
    {
        return max(60, (int) config('orders.busy_fee.demand_max_age_seconds', 180));
    }
}
