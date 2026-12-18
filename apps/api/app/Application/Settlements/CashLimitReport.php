<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Cities\CashLimits;
use App\Models\DriverCashEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Drivers holding more cash than their city allows, or close to it
 * (enterprise gaps B2), for the finance page: who to call in to hand cash
 * in. Drivers over the limit get no cash orders until they do.
 */
final class CashLimitReport
{
    public function __construct(private readonly CashLimits $limits) {}

    /**
     * The cash these drivers hold, by currency: collected and not yet
     * handed in. Drivers holding nothing are left out.
     *
     * @param  list<string>  $driverIds  public ids
     * @return list<array{driver_id: string, cash: list<array{currency: string, minor: int}>}>
     */
    public function heldBy(array $driverIds): array
    {
        // Through the ledger's own relation to the driver, like the list above.
        $rows = DriverCashEntry::query()
            ->whereHas('driver', fn ($q) => $q->whereIn('public_id', $driverIds))
            ->groupBy('driver_id', 'currency')
            ->havingRaw('sum(amount_minor) > 0')
            ->selectRaw('driver_id, currency, sum(amount_minor) as held')
            ->toBase()
            ->get();
        $publicIds = DriverCashEntry::query()->whereIn('driver_id', $rows->pluck('driver_id')->unique()->values())
            ->select(DB::raw('distinct on (driver_id) driver_id, id'))->orderBy('driver_id')->orderBy('id')
            ->with('driver:id,public_id')->get()
            ->mapWithKeys(fn (DriverCashEntry $e): array => [(int) $e->driver_id => (string) $e->driver?->getAttribute('public_id')]);

        $held = [];
        foreach ($rows as $row) {
            $held[(string) ($publicIds[(int) $row->driver_id] ?? '')][] = ['currency' => (string) $row->currency, 'minor' => (int) $row->held];
        }

        return array_map(fn (string $id, array $cash): array => ['driver_id' => $id, 'cash' => $cash], array_keys($held), array_values($held));
    }

    /**
     * Over the limit first, then above the warning amount; most held first.
     *
     * @return list<array{driver_id: ?string, name: ?string, level: string, currency: string, held_minor: int, limit_minor: ?int, warning_minor: ?int, over_by_minor: int, to_hand_in_minor: int, last_hand_in_at: ?string}>
     */
    public function driversToCallIn(): array
    {
        $balances = DB::table('driver_cash_entries')
            ->groupBy('driver_id', 'currency')
            ->havingRaw('sum(amount_minor) > 0')
            ->selectRaw("driver_id, currency, sum(amount_minor) as held, max(occurred_at) filter (where kind = 'handed_in') as last_hand_in")
            ->get()
            ->groupBy('driver_id');

        if ($balances->isEmpty()) {
            return [];
        }

        // One entry per driver, to reach the driver (and their city and
        // name) through the ledger's own relation.
        $entries = DriverCashEntry::query()->whereIn('driver_id', $balances->keys())
            ->select(DB::raw('distinct on (driver_id) driver_id, id'))->orderBy('driver_id')->orderBy('id')
            ->with('driver.user:id,name')->get()->keyBy('driver_id');

        $out = [];
        foreach ($balances as $driverId => $rows) {
            $driver = $entries->get($driverId)?->getRelationValue('driver');

            if ($driver === null) {
                continue;
            }

            $held = [];
            $lastHandIn = null;
            foreach ($rows as $row) {
                $held[(string) $row->currency] = (int) $row->held;
                if ($row->last_hand_in !== null && ($lastHandIn === null || (string) $row->last_hand_in > $lastHandIn)) {
                    $lastHandIn = (string) $row->last_hand_in;
                }
            }

            $status = $this->limits->assess((int) $driver->getAttribute('city_id'), $held);

            if (! in_array($status['level'], [CashLimits::OVER, CashLimits::WARNING], true)) {
                continue;
            }

            $out[] = [
                'driver_id' => (string) $driver->getAttribute('public_id'),
                'name' => $driver->getRelationValue('user')?->getAttribute('name'),
                'level' => $status['level'],
                'currency' => $status['currency'],
                'held_minor' => $status['held_minor'],
                'limit_minor' => $status['limit_minor'],
                'warning_minor' => $status['warning_minor'],
                'over_by_minor' => $status['over_by_minor'],
                'to_hand_in_minor' => $status['to_hand_in_minor'],
                'last_hand_in_at' => $lastHandIn === null ? null : CarbonImmutable::parse($lastHandIn)->toIso8601String(),
            ];
        }

        usort($out, fn (array $a, array $b): int => [$a['level'] !== CashLimits::OVER, -$a['held_minor']] <=> [$b['level'] !== CashLimits::OVER, -$b['held_minor']]);

        return $out;
    }
}
