<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Cities\CityDemand;
use App\Domain\Deliveries\DeliveryStage;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;

/**
 * Orders waiting for a driver against drivers online, per city (tracker
 * G-124, #59).
 *
 * Dispatch owns both numbers, so dispatch counts them, once a minute
 * (`dispatch:measure-demand`), and leaves the reading where pricing can see
 * it (CityDemand). The busy-time fee then never counts deliveries itself.
 *
 * Waiting: a live delivery nobody has accepted yet. Online: a driver marked
 * online whose app sent a position recently, busy or not - the question is
 * how many people are working, not how many are free this second.
 */
final class DispatchPressure
{
    public function __construct(private readonly CityDemand $demand) {}

    /** @return array<int, array{waiting: int, online: int}> city id => reading */
    public function measure(): array
    {
        $waiting = [];

        Delivery::query()
            ->whereNull('driver_id')
            ->whereNotIn('stage', [
                DeliveryStage::Delivered->value,
                DeliveryStage::Cancelled->value,
                DeliveryStage::Reassigned->value,
            ])
            ->with('order.branch:id,city_id')
            ->get(['id', 'order_id'])
            ->each(function (Delivery $delivery) use (&$waiting): void {
                $cityId = (int) $delivery->order?->getRelationValue('branch')?->getAttribute('city_id');

                if ($cityId > 0) {
                    $waiting[$cityId] = ($waiting[$cityId] ?? 0) + 1;
                }
            });

        $online = Driver::query()
            ->where('availability', 'online')
            ->whereHas('currentLocation', fn ($q) => $q->where('recorded_at', '>', now()->subSeconds((int) config('dispatch.location_ttl_seconds'))))
            ->selectRaw('city_id, count(*) as drivers')
            ->groupBy('city_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->city_id => (int) $row->drivers])
            ->all();

        $readings = [];

        foreach (City::query()->where('active', true)->pluck('id') as $cityId) {
            $readings[(int) $cityId] = [
                'waiting' => $waiting[(int) $cityId] ?? 0,
                'online' => $online[(int) $cityId] ?? 0,
            ];
            $this->demand->record((int) $cityId, $readings[(int) $cityId]['waiting'], $readings[(int) $cityId]['online']);
        }

        return $readings;
    }
}
