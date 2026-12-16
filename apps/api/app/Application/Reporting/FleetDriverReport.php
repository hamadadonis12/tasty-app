<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Cities\CashLimits;
use App\Application\Dispatch\AcceptanceRate;
use App\Application\Drivers\DocumentExpiry;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Orders\OrderArrival;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverShift;
use Carbon\CarbonImmutable;

/**
 * A fleet partner's drivers (docs/fleet/README.md): the list with the
 * figures a fleet runs on, and one driver's page.
 *
 * Figures are the fleet's own drivers only. "On time" is the share of
 * deliveries that arrived before the end of the window the customer was
 * shown (OrderArrival), the same rule as the live board.
 */
final class FleetDriverReport
{
    private const DAYS = 7;

    /** Papers ending within this many days are "expiring". */
    private const EXPIRING_WITHIN_DAYS = 30;

    public function __construct(
        private readonly DriverCash $cash,
        private readonly CashLimits $limits,
        private readonly DocumentExpiry $documents,
    ) {}

    /**
     * @return array{summary: array{drivers: int, online: int, waiting_approval: int, papers_attention: int, paused: int}, drivers: list<array<string, mixed>>}
     */
    public function list(int $fleetId): array
    {
        $now = CarbonImmutable::now();
        $drivers = Driver::query()->where('fleet_partner_id', $fleetId)
            ->with(['user:id,name', 'activeVehicle', 'currentDelivery'])
            ->orderBy('id')->get();

        $stats = $this->deliveryStats($drivers->pluck('id')->all(), $now->subDays(self::DAYS));

        $rows = $drivers->map(function (Driver $driver) use ($stats, $now): array {
            $s = $stats[(int) $driver->id] ?? ['delivered' => 0, 'on_time' => 0];
            $cash = $this->limits->assess((int) $driver->getAttribute('city_id'), $this->cash->heldBy((int) $driver->id));

            return [
                'driver_id' => $driver->public_id,
                'name' => $driver->user?->name,
                'status' => $this->status($driver, $now),
                'kyc_status' => $driver->kyc_status->value,
                'vehicle_type' => $driver->activeVehicle?->type?->value,
                'plate' => $driver->activeVehicle?->getAttribute('plate'),
                'deliveries_7d' => $s['delivered'],
                'on_time_percent' => $s['delivered'] === 0 ? null : (int) round($s['on_time'] * 100 / $s['delivered']),
                'rating' => $this->rating($driver),
                'cash_held_minor' => $cash['held_minor'],
                'cash_currency' => $cash['currency'],
                'cash_level' => $cash['level'],
                'papers' => $this->papers($driver),
            ];
        })->values()->all();

        $statuses = array_count_values(array_column($rows, 'status'));
        $papers = array_count_values(array_column($rows, 'papers'));

        return [
            'summary' => [
                'drivers' => count($rows),
                'online' => ($statuses['online'] ?? 0) + ($statuses['delivering'] ?? 0),
                'waiting_approval' => $statuses['not_approved'] ?? 0,
                'papers_attention' => ($papers['expired'] ?? 0) + ($papers['expiring'] ?? 0) + ($papers['missing'] ?? 0),
                'paused' => $statuses['paused'] ?? 0,
            ],
            'drivers' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    public function profile(Driver $driver): array
    {
        $now = CarbonImmutable::now();
        $driver->loadMissing(['user', 'activeVehicle', 'currentDelivery', 'city']);
        $tz = (string) ($driver->city?->getAttribute('timezone') ?? config('app.timezone'));

        $from = $now->setTimezone($tz)->startOfDay()->subDays(self::DAYS - 1);
        $delivered = Delivery::query()->where('driver_id', $driver->id)->where('stage', DeliveryStage::Delivered->value)
            ->where('delivered_at', '>=', $now->subDays(30))->get(['delivered_at', 'dropoff_eta_at']);

        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $day = $from->addDays($i);
            $days[] = [
                'date' => $day->toDateString(),
                'deliveries' => $delivered->filter(fn (Delivery $d): bool => $d->delivered_at !== null
                    && CarbonImmutable::instance($d->delivered_at)->setTimezone($tz)->isSameDay($day))->count(),
            ];
        }

        $onTime = $delivered->filter(fn (Delivery $d): bool => ! (OrderArrival::bounds($d->dropoff_eta_at, $d->delivered_at)['late'] ?? false))->count();
        $held = $this->cash->heldBy((int) $driver->id);
        $acceptance = app(AcceptanceRate::class)->forDriver((int) $driver->id);

        return [
            'driver_id' => $driver->public_id,
            'name' => $driver->user?->name,
            // The fleet employs the driver and already has their number.
            'phone' => $driver->user?->getAttribute('phone'),
            'status' => $this->status($driver, $now),
            'kyc_status' => $driver->kyc_status->value,
            'paused_reason' => $driver->getAttribute('fleet_paused_reason'),
            'joined_at' => $driver->created_at?->toIso8601String(),
            'vehicle' => $driver->activeVehicle === null ? null : [
                'type' => $driver->activeVehicle->type->value,
                'plate' => $driver->activeVehicle->getAttribute('plate'),
                'model' => $driver->activeVehicle->getAttribute('model'),
            ],
            'rating' => $this->rating($driver),
            'rating_count' => (int) $driver->getAttribute('rating_count'),
            'deliveries_30d' => $delivered->count(),
            'on_time_percent' => $delivered->isEmpty() ? null : (int) round($onTime * 100 / $delivered->count()),
            'acceptance_percent' => $acceptance['rate'] === null ? null : (int) round($acceptance['rate']),
            'last_7_days' => $days,
            'papers' => $this->documents->summary($driver)['documents'],
            'papers_state' => $this->papers($driver),
            'cash' => [
                'held' => collect($held)->map(fn (int $minor, string $currency): array => ['currency' => $currency, 'held_minor' => $minor])->values()->all(),
                'limit' => $this->limits->assess((int) $driver->getAttribute('city_id'), $held),
            ],
            'next_shifts' => DriverShift::query()->where('driver_id', $driver->id)->where('status', 'booked')
                ->where('ends_at', '>', $now)->orderBy('starts_at')->limit(3)->get()
                ->map(fn (DriverShift $s): array => ['id' => $s->public_id, 'starts_at' => $s->starts_at->toIso8601String(), 'ends_at' => $s->ends_at->toIso8601String()])
                ->values()->all(),
        ];
    }

    private function status(Driver $driver, CarbonImmutable $now): string
    {
        return match (true) {
            $driver->getAttribute('fleet_paused_at') !== null => 'paused',
            ! $driver->kyc_status->permitsWork() => 'not_approved',
            $driver->relationLoaded('currentDelivery') && $driver->getRelation('currentDelivery') !== null => 'delivering',
            $driver->isOnline() => 'online',
            default => 'offline',
        };
    }

    private function rating(Driver $driver): ?float
    {
        $count = (int) $driver->getAttribute('rating_count');

        return $count === 0 ? null : round((int) $driver->getAttribute('rating_total') / $count, 1);
    }

    /** expired | expiring | missing | ok */
    private function papers(Driver $driver): string
    {
        $summary = $this->documents->summary($driver);

        if ($summary['expired'] !== []) {
            return 'expired';
        }
        if ($summary['documents'] === []) {
            return 'missing';
        }
        foreach ($summary['documents'] as $doc) {
            if (is_int($doc['days_left'] ?? null) && $doc['days_left'] <= self::EXPIRING_WITHIN_DAYS) {
                return 'expiring';
            }
        }

        return 'ok';
    }

    /**
     * @param  list<int>  $driverIds
     * @return array<int, array{delivered: int, on_time: int}>
     */
    private function deliveryStats(array $driverIds, CarbonImmutable $since): array
    {
        if ($driverIds === []) {
            return [];
        }

        $out = [];
        Delivery::query()->whereIn('driver_id', $driverIds)->where('stage', DeliveryStage::Delivered->value)
            ->where('delivered_at', '>=', $since)->get(['driver_id', 'delivered_at', 'dropoff_eta_at'])
            ->each(function (Delivery $d) use (&$out): void {
                $id = (int) $d->driver_id;
                $out[$id] ??= ['delivered' => 0, 'on_time' => 0];
                $out[$id]['delivered']++;
                if (! (OrderArrival::bounds($d->dropoff_eta_at, $d->delivered_at)['late'] ?? false)) {
                    $out[$id]['on_time']++;
                }
            });

        return $out;
    }
}
