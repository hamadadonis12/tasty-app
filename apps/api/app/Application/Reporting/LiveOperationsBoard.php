<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderArrival;
use App\Models\Branch;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the live operations map shows (close-out: live operations map).
 *
 * Every delivery still in progress, every online driver, and which orders
 * are late. Read-only: the actions on the map (reassign, give to a chosen
 * driver, cancel) go through the delivery endpoints, which apply the same
 * rules as anywhere else.
 *
 * "Late" has three plain causes, each shown with its own reason:
 *  - past_arrival_window: the arrival window the customer was shown has
 *    ended and the food has not arrived (OrderArrival, the same window the
 *    customer app shows);
 *  - no_driver: the order has waited for a driver longer than
 *    NO_DRIVER_AFTER_MINUTES;
 *  - stuck: nothing has happened on the delivery for
 *    Delivery::STUCK_AFTER_MINUTES (the dashboard's own definition).
 *
 * The customer's drop-off point is rounded to about 100 metres. Operations
 * needs the part of town to plan, not the doorstep; the full address stays
 * on the order page, where opening it is a deliberate step.
 */
final class LiveOperationsBoard
{
    /** Waiting this long for a driver counts as late. */
    public const NO_DRIVER_AFTER_MINUTES = 10;

    /** At most this many orders on the map at once; the rest are counted. */
    public const MAX_ORDERS = 500;

    /** Stage groups the map filters by. */
    public const STAGE_GROUPS = [
        'waiting' => [DeliveryStage::OfferPending],
        'to_restaurant' => [DeliveryStage::Assigned, DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant],
        'to_customer' => [DeliveryStage::PickedUp, DeliveryStage::ToCustomer, DeliveryStage::Arrived, DeliveryStage::Handover],
    ];

    /**
     * @param  array{city?: ?string, stage?: ?string, late_only?: bool, vehicle?: ?string}  $filters
     * @param  list<int>|null  $allowedCities  the cities the viewer is limited to, null for all (tracker B1)
     * @return array{
     *     generated_at: string,
     *     counts: array{active: int, late: int, waiting_for_driver: int, online_drivers: int, free_drivers: int},
     *     orders: list<array<string, mixed>>,
     *     truncated: bool,
     *     drivers: list<array<string, mixed>>|null
     * }
     */
    public function snapshot(array $filters, bool $withDriverPositions, ?array $allowedCities = null): array
    {
        $now = CarbonImmutable::now();
        $cityId = $this->cityId($filters['city'] ?? null);

        $stages = isset($filters['stage'], self::STAGE_GROUPS[$filters['stage']])
            ? self::STAGE_GROUPS[$filters['stage']]
            : array_merge(...array_values(self::STAGE_GROUPS));

        $query = Delivery::query()
            ->whereIn('stage', array_map(fn (DeliveryStage $s): string => $s->value, $stages))
            ->when($cityId !== null, fn (Builder $q) => $q->whereHas('order.branch', fn (Builder $b) => $b->where('city_id', $cityId)))
            ->when($allowedCities !== null, fn (Builder $q) => $q->whereHas('order.branch', fn (Builder $b) => $b->whereIn('city_id', $allowedCities)))
            ->when(($filters['vehicle'] ?? null) !== null, fn (Builder $q) => $q->whereHas(
                'driver.activeVehicle',
                fn (Builder $v) => $v->where('type', $filters['vehicle']),
            ))
            ->with(['order.branch.restaurant', 'order.address', 'driver.user', 'driver.activeVehicle'])
            ->orderBy('id');

        $rows = [];
        $late = 0;
        $waiting = 0;
        $total = 0;

        // In chunks: a busy evening must not load every row at once.
        foreach ($query->lazyById(200) as $delivery) {
            $row = $this->order($delivery, $now);
            $total++;
            $late += $row['late'] ? 1 : 0;
            $waiting += $row['stage_group'] === 'waiting' ? 1 : 0;

            if (($filters['late_only'] ?? false) && ! $row['late']) {
                continue;
            }
            if (count($rows) < self::MAX_ORDERS) {
                $rows[] = $row;
            }
        }

        // Late ones first, the latest at the top; then the oldest orders.
        usort($rows, fn (array $a, array $b): int => [$b['late'], $b['minutes_late'], $a['placed_at']] <=> [$a['late'], $a['minutes_late'], $b['placed_at']]);

        $drivers = Driver::query()->where('availability', 'online')
            ->when($cityId !== null, fn (Builder $q) => $q->where('city_id', $cityId))
            ->when($allowedCities !== null, fn (Builder $q) => $q->whereIn('city_id', $allowedCities))
            ->when(($filters['vehicle'] ?? null) !== null, fn (Builder $q) => $q->whereHas('activeVehicle', fn (Builder $v) => $v->where('type', $filters['vehicle'])))
            ->with(['user:id,name', 'currentLocation', 'activeVehicle'])
            ->withCount('liveDeliveries')
            ->orderBy('id')
            ->get();

        return [
            'generated_at' => $now->toIso8601String(),
            'counts' => [
                'active' => $total,
                'late' => $late,
                'waiting_for_driver' => $waiting,
                'online_drivers' => $drivers->count(),
                'free_drivers' => $drivers->where('live_deliveries_count', 0)->count(),
            ],
            'orders' => $rows,
            'truncated' => count($rows) >= self::MAX_ORDERS,
            'drivers' => $withDriverPositions
                ? $drivers->map(fn (Driver $d): array => $this->driver($d, $now))->values()->all()
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function order(Delivery $delivery, CarbonImmutable $now): array
    {
        $order = $delivery->order;
        $branch = $order instanceof Order ? $order->getRelationValue('branch') : null;
        $dropoff = $order instanceof Order ? $order->dropoff() : ['lat' => null, 'lng' => null];
        /** @var DeliveryStage $stage */
        $stage = $delivery->stage;
        $group = $this->groupOf($stage);

        [$lateReason, $minutesLate] = $this->lateness($delivery, $group, $now);

        $driver = $delivery->getRelationValue('driver');

        return [
            'delivery_id' => $delivery->public_id,
            'order_id' => $order?->public_id,
            'order_reference' => $order?->reference,
            'stage' => $stage->value,
            'stage_group' => $group,
            'restaurant' => $branch instanceof Branch ? $branch->restaurant?->name : null,
            'branch' => $branch instanceof Branch ? [
                'name' => $branch->name,
                'lat' => $branch->lat,
                'lng' => $branch->lng,
            ] : null,
            'dropoff' => [
                'area' => $order instanceof Order ? $order->dropoffArea() : null,
                'lat' => $dropoff['lat'] === null ? null : round((float) $dropoff['lat'], 3),
                'lng' => $dropoff['lng'] === null ? null : round((float) $dropoff['lng'], 3),
            ],
            'driver' => $driver instanceof Driver ? [
                'id' => $driver->public_id,
                'name' => $driver->user?->name,
                'vehicle_type' => $driver->activeVehicle?->type?->value,
            ] : null,
            'placed_at' => $order?->placed_at?->toIso8601String() ?? $delivery->created_at?->toIso8601String(),
            'dropoff_eta_at' => $delivery->dropoff_eta_at?->toIso8601String(),
            'updated_at' => $delivery->updated_at?->toIso8601String(),
            'late' => $lateReason !== null,
            'late_reason' => $lateReason,
            'minutes_late' => $minutesLate,
            // Only before the food is collected may it change hands (NF-035).
            'can_reassign' => $driver instanceof Driver && in_array($stage->value, Delivery::BEFORE_PICKUP, true),
            'can_offer_to_driver' => $group === 'waiting' || in_array($stage->value, Delivery::BEFORE_PICKUP, true),
        ];
    }

    /** @return array<string, mixed> */
    private function driver(Driver $driver, CarbonImmutable $now): array
    {
        $location = $driver->currentLocation;
        $ttl = (int) config('dispatch.location_ttl_seconds');

        return [
            'driver_id' => $driver->public_id,
            'name' => $driver->user?->name,
            'vehicle_type' => $driver->activeVehicle?->type?->value,
            'live_deliveries' => (int) $driver->getAttribute('live_deliveries_count'),
            'location' => $location === null ? null : [
                'lat' => (float) $location->lat,
                'lng' => (float) $location->lng,
                'recorded_at' => $location->recorded_at->toIso8601String(),
                'age_seconds' => (int) $location->recorded_at->diffInSeconds($now),
                // Older than dispatch trusts: drawn greyed out, not as live.
                'is_fresh' => $location->recorded_at->gt($now->subSeconds($ttl)),
            ],
        ];
    }

    private function groupOf(DeliveryStage $stage): string
    {
        foreach (self::STAGE_GROUPS as $name => $stages) {
            if (in_array($stage, $stages, true)) {
                return $name;
            }
        }

        return 'other';
    }

    /** @return array{0: ?string, 1: int} the reason and how many minutes late */
    private function lateness(Delivery $delivery, string $group, CarbonImmutable $now): array
    {
        $window = OrderArrival::window($delivery->dropoff_eta_at, $now);
        if ($window !== null && $window['status'] === 'late') {
            return ['past_arrival_window', (int) CarbonImmutable::parse($window['to'])->diffInMinutes($now)];
        }

        if ($group === 'waiting') {
            $since = $delivery->created_at === null ? $now : CarbonImmutable::instance($delivery->created_at);
            $waited = (int) $since->diffInMinutes($now);
            if ($waited >= self::NO_DRIVER_AFTER_MINUTES) {
                return ['no_driver', $waited - self::NO_DRIVER_AFTER_MINUTES];
            }
        }

        if ($delivery->updated_at !== null && $delivery->updated_at->lt($now->subMinutes(Delivery::STUCK_AFTER_MINUTES))) {
            return ['stuck', (int) CarbonImmutable::instance($delivery->updated_at)->addMinutes(Delivery::STUCK_AFTER_MINUTES)->diffInMinutes($now)];
        }

        return [null, 0];
    }

    private function cityId(?string $publicId): ?int
    {
        if ($publicId === null || $publicId === '') {
            return null;
        }

        // An unknown city shows nothing rather than everything.
        return (int) (City::query()->where('public_id', $publicId)->value('id') ?? -1);
    }
}
