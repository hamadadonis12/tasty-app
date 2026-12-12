<?php

declare(strict_types=1);

namespace App\Application\Zones;

use App\Models\Branch;
use App\Models\CustomerAddress;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryZone;

/**
 * Who a zone's cells reach (enterprise gaps A4): the customers' saved
 * addresses and the branches inside, and the delivery fee the zone charges.
 * Read-only, for the zone tool's preview. Part of Reporting, which may read
 * every module's data (docs/architecture/service-boundaries.md).
 *
 * Addresses are personal data: only counts by commune and map points
 * rounded to about 100 m are returned, never a street, a name or a phone.
 */
final class ZoneImpact
{
    private const SAMPLE_POINTS = 300;

    /**
     * @param  list<string>  $cells
     * @param  list<string>  $removedCells  cells the change would take away, for "addresses lost"
     * @return array{addresses: array{count: int, by_commune: list<array{commune: string, count: int}>, sample: list<array{lat: float, lng: float}>, lost: int}, branches: list<array{id: string, name: string, restaurant: ?string, zone_id: ?string, zone_name: ?string}>}
     */
    public function forCells(array $cells, int $cityId, array $removedCells = []): array
    {
        $count = 0;
        $byCommune = [];
        $sample = [];
        $lost = 0;

        foreach (array_chunk($cells, 5000) as $chunk) {
            $count += CustomerAddress::query()->whereIn('h3_cell', $chunk)->count();

            foreach (CustomerAddress::query()->whereIn('h3_cell', $chunk)
                ->selectRaw("coalesce(nullif(trim(commune), ''), '') as commune_name, count(*) as n")
                ->groupBy('commune_name')->toBase()->get() as $row) {
                $name = (string) $row->commune_name;
                $byCommune[$name] = ($byCommune[$name] ?? 0) + (int) $row->n;
            }

            if (count($sample) < self::SAMPLE_POINTS) {
                foreach (CustomerAddress::query()->whereIn('h3_cell', $chunk)->limit(self::SAMPLE_POINTS - count($sample))
                    ->toBase()->get(['lat', 'lng']) as $row) {
                    $sample[] = ['lat' => round((float) $row->lat, 3), 'lng' => round((float) $row->lng, 3)];
                }
            }
        }

        foreach (array_chunk($removedCells, 5000) as $chunk) {
            $lost += CustomerAddress::query()->whereIn('h3_cell', $chunk)->count();
        }

        arsort($byCommune);
        $communes = [];
        foreach (array_slice($byCommune, 0, 20, true) as $name => $n) {
            $communes[] = ['commune' => (string) $name, 'count' => $n];
        }

        $branches = [];
        foreach (array_chunk($cells, 5000) as $chunk) {
            foreach (Branch::query()->where('city_id', $cityId)->whereIn('h3_cell', $chunk)
                ->with(['restaurant:id,name', 'deliveryZone:id,public_id,name'])->orderBy('name')->limit(200)->get() as $branch) {
                $zone = $branch->deliveryZone;
                $branches[] = [
                    'id' => (string) $branch->public_id,
                    'name' => (string) $branch->name,
                    'restaurant' => $branch->restaurant?->getAttribute('name'),
                    'zone_id' => $zone?->public_id,
                    'zone_name' => $zone?->name,
                ];
            }
        }

        return [
            'addresses' => ['count' => $count, 'by_commune' => $communes, 'sample' => $sample, 'lost' => $lost],
            'branches' => $branches,
        ];
    }

    /**
     * The fee rule orders in this zone are priced by: its own, or the
     * default rule when it has none (DeliveryPricing). Changed on the
     * Pricing page, which needs the pricing permission.
     *
     * @return array{source: 'zone'|'default'|'none', id: ?string, name: ?string, base_fee_centimes: ?int, per_ring_centimes: ?int, minimum_order_centimes: ?int, currency: ?string}
     */
    public function feeRule(DeliveryZone $zone): array
    {
        $own = DeliveryFeeRule::query()->where('active', true)->where('delivery_zone_id', $zone->getKey())->first();
        $rule = $own ?? DeliveryFeeRule::query()->where('active', true)->whereNull('delivery_zone_id')->first();

        return [
            'source' => $own !== null ? 'zone' : ($rule !== null ? 'default' : 'none'),
            'id' => $rule?->public_id,
            'name' => $rule?->name,
            'base_fee_centimes' => $rule?->base_fee_centimes,
            'per_ring_centimes' => $rule?->per_ring_centimes,
            'minimum_order_centimes' => $rule?->minimum_order_centimes,
            'currency' => $rule === null ? null : (string) ($rule->getAttribute('currency') ?? 'CDF'),
        ];
    }
}
