<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Cities\CashLimits;
use App\Application\Settlements\DriverPayoutCalendar;
use App\Application\Settlements\FleetCash;
use App\Domain\Deliveries\DriverCash;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\SettlementStatement;
use Carbon\CarbonImmutable;

/**
 * A fleet partner's money (docs/fleet/README.md), for its owner.
 *
 * TastyLife pays a fleet what its drivers earned: each driver's weekly
 * statement (settlements:generate) is the record, and an administrator
 * marks it paid. This page adds them up per week, estimates the next one
 * from what was earned since the last statements, and shows the cash the
 * fleet's drivers and the fleet itself still hold for TastyLife, which is
 * taken off.
 */
final class FleetMoney
{
    public function __construct(
        private readonly DriverCash $cash,
        private readonly CashLimits $limits,
        private readonly FleetCash $fleetCash,
    ) {}

    /** @return array<string, mixed> */
    public function summary(int $fleetId, int $cityId): array
    {
        $drivers = Driver::query()->where('fleet_partner_id', $fleetId)->with('user:id,name')->orderBy('id')->get();
        $ids = $drivers->pluck('id')->all();
        $currency = $this->limits->forCity($cityId)['currency'];

        // Earned since each driver's last statement: what the next one holds.
        $lastEnds = SettlementStatement::query()->where('party_type', 'driver')->whereIn('driver_id', $ids)
            ->groupBy('driver_id')->selectRaw('driver_id, max(period_end) as last_end')->pluck('last_end', 'driver_id');

        $earned = [];
        foreach ($ids as $id) {
            $since = $lastEnds->get($id);
            DriverEarning::query()->where('driver_id', $id)
                ->when($since !== null, fn ($q) => $q->where('earned_at', '>=', $since))
                ->get(['amount_centimes', 'currency', 'kind', 'breakdown'])
                ->each(function (DriverEarning $e) use (&$earned): void {
                    // A tip taken in cash is already in the driver's hand.
                    if ($e->collectedInCash()) {
                        return;
                    }
                    $c = (string) $e->getAttribute('currency');
                    $earned[$c] ??= ['deliveries' => 0, 'tips' => 0];
                    $earned[$c][$e->getAttribute('kind') === DriverEarning::TIP ? 'tips' : 'deliveries'] += (int) $e->amount_centimes;
                });
        }

        $cashByDriver = [];
        $driversHold = [];
        foreach ($drivers as $driver) {
            $held = $this->cash->heldBy((int) $driver->id);
            foreach ($held as $c => $minor) {
                $driversHold[$c] = ($driversHold[$c] ?? 0) + $minor;
            }
            if ($held === []) {
                continue;
            }
            $assessed = $this->limits->assess((int) $driver->getAttribute('city_id'), $held);
            $cashByDriver[] = [
                'driver_id' => $driver->public_id,
                'name' => $driver->user?->name,
                'held_minor' => $assessed['held_minor'],
                'currency' => $assessed['currency'],
                'limit_minor' => $assessed['limit_minor'],
                'level' => $assessed['level'],
            ];
        }
        usort($cashByDriver, fn (array $a, array $b): int => $b['held_minor'] <=> $a['held_minor']);

        $fleetHolds = $this->fleetCash->heldBy($fleetId);
        $currencies = array_values(array_unique(array_merge([$currency], array_keys($earned), array_keys($driversHold), array_keys($fleetHolds))));

        $next = [];
        foreach ($currencies as $c) {
            $deliveries = $earned[$c]['deliveries'] ?? 0;
            $tips = $earned[$c]['tips'] ?? 0;
            $cash = ($driversHold[$c] ?? 0) + ($fleetHolds[$c] ?? 0);
            $next[] = [
                'currency' => $c,
                'deliveries_minor' => $deliveries,
                'tips_minor' => $tips,
                'cash_held_minor' => $cash,
                'estimate_minor' => $deliveries + $tips - $cash,
            ];
        }

        return [
            'currency' => $currency,
            'next_statement_at' => DriverPayoutCalendar::nextStatementAt(CarbonImmutable::now())->toIso8601String(),
            'paid_within_days' => config('settlements.driver_paid_within_days') === null ? null : (int) config('settlements.driver_paid_within_days'),
            'next_payout' => $next,
            'cash_by_driver' => $cashByDriver,
            'fleet_holds' => collect($fleetHolds)->map(fn (int $m, string $c): array => ['currency' => $c, 'held_minor' => $m])->values()->all(),
            'fleet_cash_recent' => $this->fleetCash->recent($fleetId, 10),
            'statements' => $this->statements($ids),
        ];
    }

    /**
     * The fleet's drivers' statements, added up per week and currency, newest first.
     *
     * @param  list<int>  $driverIds
     * @return list<array{period_start: string, period_end: string, currency: string, drivers: int, gross_minor: int, net_minor: int, status: string}>
     */
    private function statements(array $driverIds): array
    {
        if ($driverIds === []) {
            return [];
        }

        return SettlementStatement::query()->where('party_type', 'driver')->whereIn('driver_id', $driverIds)
            ->groupBy('period_start', 'period_end', 'currency')
            ->selectRaw("period_start, period_end, currency, count(*) as drivers, sum(gross_minor) as gross, sum(net_minor) as net, count(*) filter (where status = 'paid') as paid")
            ->orderByDesc('period_start')->limit(12)->toBase()->get()
            ->map(fn ($r): array => [
                'period_start' => CarbonImmutable::parse((string) $r->period_start)->toIso8601String(),
                'period_end' => CarbonImmutable::parse((string) $r->period_end)->toIso8601String(),
                'currency' => (string) $r->currency,
                'drivers' => (int) $r->drivers,
                'gross_minor' => (int) $r->gross,
                'net_minor' => (int) $r->net,
                'status' => (int) $r->paid === (int) $r->drivers ? 'paid' : ((int) $r->paid === 0 ? 'issued' : 'part_paid'),
            ])->values()->all();
    }
}
