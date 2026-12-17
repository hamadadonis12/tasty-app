<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Cities\CashLimits;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Orders\OrderArrival;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\Driver;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What a fleet partner sees live (docs/fleet/README.md): its own drivers on
 * the map, what each is doing, the orders they carry, the day's figures, and
 * what needs someone now. Read-only; the actions go through the fleet's own
 * endpoints.
 *
 * Only the fleet's drivers and their deliveries. The customer is never
 * named: a delivery shows the restaurant and the part of town it goes to,
 * rounded to about 100 metres, as on TastyLife's own operations map.
 */
final class FleetBoard
{
    /** Online and free for this long counts as idle. */
    public const IDLE_AFTER_MINUTES = 10;

    /** No position for this long is worth a look. */
    public const NO_SIGNAL_AFTER_MINUTES = 3;

    /** The stage bar: four steps from accepted to handover. */
    private const STEPS = [
        DeliveryStage::Assigned->value => 1, DeliveryStage::ToRestaurant->value => 1,
        DeliveryStage::AtRestaurant->value => 2,
        DeliveryStage::PickedUp->value => 3, DeliveryStage::ToCustomer->value => 3,
        DeliveryStage::Arrived->value => 4, DeliveryStage::Handover->value => 4,
    ];

    public function __construct(
        private readonly DriverCash $cash,
        private readonly CashLimits $limits,
    ) {}

    /**
     * @return array{
     *     generated_at: string,
     *     counts: array{drivers: int, online: int, delivering: int, free: int, idle: int, late: int, delivered_today: int, on_time_percent: ?int},
     *     drivers: list<array<string, mixed>>,
     *     deliveries: list<array<string, mixed>>,
     *     alerts: list<array{kind: string, driver_id: ?string, delivery_id: ?string, name: ?string, detail: string, minutes: int}>
     * }
     */
    public function snapshot(int $fleetId, string $timezone): array
    {
        $now = CarbonImmutable::now();
        $ttl = (int) config('dispatch.location_ttl_seconds');

        $drivers = Driver::query()->where('fleet_partner_id', $fleetId)
            ->with(['user:id,name', 'currentLocation', 'activeVehicle', 'currentDelivery.order.branch.restaurant'])
            ->orderBy('id')->get();

        $deliveries = [];
        $driverRows = [];
        $alerts = [];
        $late = 0;

        foreach ($drivers as $driver) {
            $delivery = $driver->relationLoaded('currentDelivery') ? $driver->getRelation('currentDelivery') : null;
            $row = $this->deliveryRow($delivery, $now);
            $status = $this->status($driver, $row !== null, $now);
            $location = $driver->currentLocation;

            $driverRows[] = [
                'driver_id' => $driver->public_id,
                'name' => $driver->user?->name,
                'status' => $status,
                'vehicle_type' => $driver->activeVehicle?->type?->value,
                'plate' => $driver->activeVehicle?->getAttribute('plate'),
                'idle_minutes' => $status === 'idle' ? (int) floor($driver->idleMinutesAt($now)) : 0,
                'delivery_id' => $row['delivery_id'] ?? null,
                'step' => $row['step'] ?? 0,
                'location' => $location === null || ! in_array($status, ['free', 'idle', 'delivering'], true) ? null : [
                    'lat' => (float) $location->lat,
                    'lng' => (float) $location->lng,
                    'age_seconds' => (int) $location->recorded_at->diffInSeconds($now),
                    'is_fresh' => $location->recorded_at->gt($now->subSeconds($ttl)),
                ],
            ];

            if ($row !== null) {
                $row['driver'] = ['id' => $driver->public_id, 'name' => $driver->user?->name];
                $deliveries[] = $row;

                if ($row['late']) {
                    $late++;
                    $alerts[] = ['kind' => 'late', 'driver_id' => $driver->public_id, 'delivery_id' => $row['delivery_id'], 'name' => $driver->user?->name,
                        'detail' => (string) $row['restaurant'], 'minutes' => $row['minutes_late']];
                }
            }

            if ($status === 'idle' && $driverRows[array_key_last($driverRows)]['idle_minutes'] >= 2 * self::IDLE_AFTER_MINUTES) {
                $alerts[] = ['kind' => 'idle', 'driver_id' => $driver->public_id, 'delivery_id' => null, 'name' => $driver->user?->name,
                    'detail' => '', 'minutes' => $driverRows[array_key_last($driverRows)]['idle_minutes']];
            }

            // No position for a few minutes: a phone off or out of signal, not a blip.
            if ($location !== null && in_array($status, ['free', 'idle', 'delivering'], true) && $location->recorded_at->lt($now->subMinutes(self::NO_SIGNAL_AFTER_MINUTES))) {
                $alerts[] = ['kind' => 'no_signal', 'driver_id' => $driver->public_id, 'delivery_id' => null, 'name' => $driver->user?->name,
                    'detail' => '', 'minutes' => (int) floor($location->recorded_at->diffInMinutes($now))];
            }
        }

        foreach ($this->overCashLimit($drivers) as $alert) {
            $alerts[] = $alert;
        }

        $order = ['late' => 0, 'cash_limit' => 1, 'no_signal' => 2, 'idle' => 3];
        usort($alerts, fn (array $a, array $b): int => [$order[$a['kind']], -$a['minutes']] <=> [$order[$b['kind']], -$b['minutes']]);

        [$deliveredToday, $onTime] = $this->today($drivers->pluck('id')->all(), $timezone, $now);
        $statuses = array_count_values(array_column($driverRows, 'status'));

        return [
            'generated_at' => $now->toIso8601String(),
            'counts' => [
                'drivers' => $drivers->count(),
                'online' => ($statuses['free'] ?? 0) + ($statuses['idle'] ?? 0) + ($statuses['delivering'] ?? 0),
                'delivering' => $statuses['delivering'] ?? 0,
                'free' => $statuses['free'] ?? 0,
                'idle' => $statuses['idle'] ?? 0,
                'late' => $late,
                'delivered_today' => $deliveredToday,
                'on_time_percent' => $deliveredToday === 0 ? null : (int) round($onTime * 100 / $deliveredToday),
            ],
            'drivers' => $driverRows,
            'deliveries' => $deliveries,
            'alerts' => array_slice($alerts, 0, 20),
        ];
    }

    /**
     * One of the fleet's deliveries, with its timeline. Null when it is not
     * carried by one of the fleet's drivers.
     *
     * @return array<string, mixed>|null
     */
    public function delivery(int $fleetId, string $deliveryPublicId): ?array
    {
        $delivery = Delivery::query()->where('public_id', $deliveryPublicId)
            ->whereHas('driver', fn ($q) => $q->where('fleet_partner_id', $fleetId))
            ->with(['order.branch.restaurant', 'driver.user', 'driver.activeVehicle'])
            ->first();

        if ($delivery === null) {
            return null;
        }

        $row = $this->deliveryRow($delivery, CarbonImmutable::now(), live: false);
        $events = DeliveryEvent::query()->where('delivery_id', $delivery->id)->orderBy('occurred_at')->orderBy('id')
            ->get(['to_stage', 'occurred_at']);

        return ($row ?? []) + [
            // The fleet employs the driver and already has their number, for "Call".
            'driver' => [
                'id' => $delivery->driver?->public_id,
                'name' => $delivery->driver?->user?->name,
                'vehicle_type' => $delivery->driver?->activeVehicle?->type?->value,
                'phone' => $delivery->driver?->user?->getAttribute('phone'),
            ],
            'timeline' => $events->map(fn (DeliveryEvent $e): array => [
                'stage' => (string) $e->getAttribute('to_stage'),
                'at' => $e->occurred_at->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function deliveryRow(?Delivery $delivery, CarbonImmutable $now, bool $live = true): ?array
    {
        if (! $delivery instanceof Delivery) {
            return null;
        }

        /** @var DeliveryStage $stage */
        $stage = $delivery->stage;
        if ($live && ! isset(self::STEPS[$stage->value])) {
            return null;
        }

        $order = $delivery->order;
        $branch = $order instanceof Order ? $order->getRelationValue('branch') : null;
        $dropoff = $order instanceof Order ? $order->dropoff() : ['lat' => null, 'lng' => null];
        $bounds = OrderArrival::bounds($delivery->dropoff_eta_at, $now);
        $active = isset(self::STEPS[$stage->value]);
        $isLate = $active && $bounds !== null && $bounds['late'];

        return [
            'delivery_id' => $delivery->public_id,
            'order_reference' => $order?->reference,
            'stage' => $stage->value,
            'step' => self::STEPS[$stage->value] ?? 0,
            'restaurant' => $branch instanceof Branch ? $branch->restaurant?->name : null,
            'pickup' => $branch instanceof Branch ? ['name' => $branch->name, 'lat' => $branch->lat, 'lng' => $branch->lng] : null,
            'dropoff' => [
                'area' => $order instanceof Order ? $order->dropoffArea() : null,
                'lat' => $dropoff['lat'] === null ? null : round((float) $dropoff['lat'], 3),
                'lng' => $dropoff['lng'] === null ? null : round((float) $dropoff['lng'], 3),
            ],
            'eta_at' => $delivery->dropoff_eta_at?->toIso8601String(),
            'eta_minutes' => $active && $delivery->dropoff_eta_at !== null ? max(0, (int) ceil($now->diffInMinutes($delivery->dropoff_eta_at, false))) : null,
            'late' => $isLate,
            'minutes_late' => $isLate ? (int) floor($bounds['to']->diffInMinutes($now)) : 0,
            'cash_to_collect_minor' => $order instanceof Order ? $order->cashToCollect() : 0,
            'currency' => (string) ($order?->getAttribute('currency') ?? 'CDF'),
            // Only before the food is collected may it change hands (NF-035).
            'can_release' => in_array($stage->value, Delivery::BEFORE_PICKUP, true),
        ];
    }

    private function status(Driver $driver, bool $delivering, CarbonImmutable $now): string
    {
        return match (true) {
            $driver->managed_by === 'fleet' && $driver->getAttribute('fleet_paused_at') !== null => 'paused',
            ! $driver->kyc_status->permitsWork() => 'not_approved',
            $delivering => 'delivering',
            ! $driver->isOnline() => 'offline',
            $driver->idleMinutesAt($now) >= self::IDLE_AFTER_MINUTES => 'idle',
            default => 'free',
        };
    }

    /**
     * @param  Collection<int, Driver>  $drivers
     * @return list<array{kind: string, driver_id: ?string, delivery_id: ?string, name: ?string, detail: string, minutes: int}>
     */
    private function overCashLimit(Collection $drivers): array
    {
        $out = [];
        foreach ($drivers as $driver) {
            $held = $this->cash->heldBy((int) $driver->id);
            if ($held === []) {
                continue;
            }
            $assessed = $this->limits->assess((int) $driver->getAttribute('city_id'), $held);
            if ($assessed['level'] === CashLimits::OVER) {
                $out[] = ['kind' => 'cash_limit', 'driver_id' => $driver->public_id, 'delivery_id' => null, 'name' => $driver->user?->name,
                    'detail' => (string) $assessed['held_minor'].' '.$assessed['currency'], 'minutes' => 0];
            }
        }

        return $out;
    }

    /**
     * Deliveries the fleet finished today in its city time, and how many
     * arrived within the window the customer was shown.
     *
     * @param  list<int>  $driverIds
     * @return array{0: int, 1: int}
     */
    private function today(array $driverIds, string $timezone, CarbonImmutable $now): array
    {
        if ($driverIds === []) {
            return [0, 0];
        }

        $rows = Delivery::query()->whereIn('driver_id', $driverIds)->where('stage', DeliveryStage::Delivered->value)
            ->where('delivered_at', '>=', $now->setTimezone($timezone)->startOfDay()->utc())
            ->get(['delivered_at', 'dropoff_eta_at']);

        $onTime = $rows->filter(function (Delivery $d): bool {
            $bounds = OrderArrival::bounds($d->dropoff_eta_at, $d->delivered_at);

            return $bounds === null || ! $bounds['late'];
        })->count();

        return [$rows->count(), $onTime];
    }
}
