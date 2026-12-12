<?php

declare(strict_types=1);

namespace App\Application\Zones;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\City;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\DeliveryZoneVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Drawing, saving and switching on delivery zones (enterprise gaps A4).
 *
 * How a zone changes, so a mistake never reaches customers by accident:
 *
 *  1. An administrator draws a shape. Saving it makes a numbered version
 *     (a draft); nothing customers see changes.
 *  2. They look at the preview: how many map cells, which other zones it
 *     overlaps, how many saved addresses and branches fall inside.
 *  3. Activating a version copies its cells into delivery_zone_cells, the
 *     table serviceability and dispatch read, and switches the zone on.
 *     The version that was in use is kept as "retired"; activating it again
 *     is how a change is undone.
 *
 * Every step is in the audit trail. A new zone starts switched off: a branch
 * placed in a zone that is off delivers nowhere (ServiceabilityService), so
 * branches should be added once the zone is active.
 */
final class ZoneEditor
{
    public function __construct(
        private readonly ZoneCells $cells,
        private readonly AuditLogger $audit,
        private readonly CatalogueCache $catalogue,
    ) {}

    /**
     * Read and check a shape, and work out its cells.
     *
     * @param  array<mixed>  $geojson
     * @return array{shape: ZoneGeometry, cells: list<string>}
     */
    public function shape(array $geojson): array
    {
        $shape = ZoneGeometry::fromGeoJson($geojson);

        return ['shape' => $shape, 'cells' => $this->cells->cellsFor($shape)];
    }

    /** @param  array<mixed>  $geojson */
    public function create(string $name, City $city, array $geojson, ?string $note, User $by): DeliveryZone
    {
        ['shape' => $shape, 'cells' => $cells] = $this->shape($geojson);

        return DB::transaction(function () use ($name, $city, $shape, $cells, $note, $by): DeliveryZone {
            $zone = DeliveryZone::create(['name' => $name, 'city_id' => $city->getKey(), 'active' => false]);
            $version = $this->newVersion($zone, $shape, $cells, $note, $by);

            $this->audit->record('zone.created', $zone, $by, $note, null, [
                'name' => $name, 'city_id' => $city->getKey(), 'version' => $version->version, 'cell_count' => $version->cell_count,
            ]);

            return $zone;
        });
    }

    /** @param  array<mixed>  $geojson */
    public function saveVersion(DeliveryZone $zone, array $geojson, ?string $note, User $by): DeliveryZoneVersion
    {
        ['shape' => $shape, 'cells' => $cells] = $this->shape($geojson);

        return DB::transaction(function () use ($zone, $shape, $cells, $note, $by): DeliveryZoneVersion {
            DeliveryZone::query()->whereKey($zone->getKey())->lockForUpdate()->first();
            $version = $this->newVersion($zone, $shape, $cells, $note, $by);

            $this->audit->record('zone.version_saved', $zone, $by, $note, null, [
                'version' => $version->version, 'cell_count' => $version->cell_count,
            ]);

            return $version;
        });
    }

    public function rename(DeliveryZone $zone, string $name, User $by): void
    {
        $before = $zone->name;
        $zone->forceFill(['name' => $name])->save();
        $this->audit->record('zone.renamed', $zone, $by, null, ['name' => $before], ['name' => $name]);
    }

    /**
     * Put a version in use: its cells become the zone's, and the zone is on.
     */
    public function activate(DeliveryZone $zone, DeliveryZoneVersion $version, User $by, ?string $reason = null): void
    {
        if ($version->delivery_zone_id !== $zone->getKey()) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        /*
         * A version saved before DISPATCH_H3_RESOLUTION changed holds cells
         * of the old size, which no address cell would ever match. Its shape
         * is the same, so its cells are worked out again at the current size.
         */
        if ($version->h3_resolution !== $this->cells->resolution()) {
            $cells = $this->cells->cellsFor(ZoneGeometry::fromGeoJson($version->geometry));
            $version->forceFill(['cells' => $cells, 'cell_count' => count($cells), 'h3_resolution' => $this->cells->resolution()]);
        }

        DB::transaction(function () use ($zone, $version, $by, $reason): void {
            DeliveryZone::query()->whereKey($zone->getKey())->lockForUpdate()->first();

            $previous = DeliveryZoneVersion::query()->where('delivery_zone_id', $zone->getKey())
                ->where('status', 'active')->first();

            if ($previous !== null && $previous->getKey() !== $version->getKey()) {
                $previous->forceFill(['status' => 'retired'])->save();
            }

            $version->forceFill(['status' => 'active', 'activated_by' => $by->id, 'activated_at' => now()])->save();

            DeliveryZoneCell::query()->where('delivery_zone_id', $zone->getKey())->delete();
            $now = now();
            foreach (array_chunk($version->cells, 1000) as $chunk) {
                DeliveryZoneCell::query()->insert(array_map(fn (string $cell): array => [
                    'delivery_zone_id' => $zone->getKey(), 'h3_cell' => $cell, 'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }

            $wasActive = (bool) $zone->active;
            $zone->forceFill(['active' => true])->save();

            $this->audit->record('zone.activated', $zone, $by, $reason,
                ['active' => $wasActive, 'version' => $previous?->version, 'cell_count' => $previous?->cell_count],
                ['active' => true, 'version' => $version->version, 'cell_count' => $version->cell_count],
            );
        });

        // Restaurant lists are cached for guests; they must see the new area.
        DB::afterCommit(fn () => $this->catalogue->bump());
    }

    /** Switch a zone off. Its branches then deliver nowhere until it is on again. */
    public function deactivate(DeliveryZone $zone, User $by, ?string $reason = null): void
    {
        DB::transaction(function () use ($zone, $by, $reason): void {
            $zone->forceFill(['active' => false])->save();
            $this->audit->record('zone.deactivated', $zone, $by, $reason, ['active' => true], ['active' => false]);
        });
        DB::afterCommit(fn () => $this->catalogue->bump());
    }

    /**
     * Which branches deliver within this zone: exactly the ones given.
     * Branches taken out go back to having no zone (they then serve only
     * their close surroundings, ServiceabilityService::withinUnzonedReach).
     *
     * @param  list<string>  $branchPublicIds
     * @return array{added: int, removed: int}
     */
    public function setBranches(DeliveryZone $zone, array $branchPublicIds, User $by): array
    {
        $branches = Branch::query()->whereIn('public_id', $branchPublicIds)->get(['id', 'public_id', 'city_id', 'delivery_zone_id']);

        if ($branches->count() !== count(array_unique($branchPublicIds))) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['branch_ids' => [__('One of those branches does not exist.')]]);
        }

        if ($branches->contains(fn (Branch $b): bool => (int) $b->getAttribute('city_id') !== (int) $zone->getAttribute('city_id'))) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['branch_ids' => [__('A branch can only use a zone in its own city.')]]);
        }

        return DB::transaction(function () use ($zone, $branches, $by): array {
            $before = Branch::query()->where('delivery_zone_id', $zone->getKey())->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $after = $branches->pluck('id')->map(fn ($id): int => (int) $id)->all();

            $removed = array_values(array_diff($before, $after));
            $added = array_values(array_diff($after, $before));

            if ($removed !== []) {
                Branch::query()->whereIn('id', $removed)->update(['delivery_zone_id' => null]);
            }
            if ($added !== []) {
                Branch::query()->whereIn('id', $added)->update(['delivery_zone_id' => $zone->getKey()]);
            }

            $this->audit->record('zone.branches_changed', $zone, $by, null, ['branch_ids' => $before], ['branch_ids' => $after]);
            DB::afterCommit(fn () => $this->catalogue->bump());

            return ['added' => count($added), 'removed' => count($removed)];
        });
    }

    /**
     * Other active zones in the same city that share cells with these.
     * Overlaps are allowed (two restaurants' zones often do); this is a
     * warning so an administrator sees it before activating.
     *
     * @param  list<string>  $cells
     * @return list<array{id: string, name: string, shared_cells: int}>
     */
    public function overlaps(int $cityId, array $cells, ?int $exceptZoneId = null): array
    {
        $zones = DeliveryZone::query()->where('city_id', $cityId)->where('active', true)
            ->when($exceptZoneId !== null, fn ($q) => $q->whereKeyNot($exceptZoneId))
            ->get(['id', 'public_id', 'name'])->keyBy('id');

        if ($zones->isEmpty()) {
            return [];
        }

        $shared = [];
        foreach (array_chunk($cells, 5000) as $chunk) {
            $rows = DeliveryZoneCell::query()->whereIn('delivery_zone_id', $zones->keys()->all())->whereIn('h3_cell', $chunk)
                ->selectRaw('delivery_zone_id, count(*) as shared')->groupBy('delivery_zone_id')->get();
            foreach ($rows as $row) {
                $id = (int) $row->getAttribute('delivery_zone_id');
                $shared[$id] = ($shared[$id] ?? 0) + (int) $row->getAttribute('shared');
            }
        }

        arsort($shared);
        $out = [];
        foreach ($shared as $id => $count) {
            $zone = $zones->get($id);
            if ($zone instanceof DeliveryZone) {
                $out[] = ['id' => (string) $zone->public_id, 'name' => (string) $zone->name, 'shared_cells' => $count];
            }
        }

        return $out;
    }

    /**
     * What a shape would do, without saving anything.
     *
     * @param  array<mixed>  $geojson
     * @param  list<array{lat: float|int|string, lng: float|int|string}>  $points  places to test, e.g. a customer's address
     * @return array{geometry: array<string, mixed>, cells: list<string>, cell_count: int, resolution: int, vertex_count: int, overlaps: list<array{id: string, name: string, shared_cells: int}>, change: ?array{cells_added: int, cells_removed: int, removed_cells: list<string>, added_cells: list<string>}, points: list<array{lat: float, lng: float, inside: bool}>}
     */
    public function preview(array $geojson, int $cityId, ?DeliveryZone $zone = null, array $points = []): array
    {
        ['shape' => $shape, 'cells' => $cells] = $this->shape($geojson);

        $change = null;
        if ($zone !== null) {
            $current = DeliveryZoneCell::query()->where('delivery_zone_id', $zone->getKey())->pluck('h3_cell')->map(fn ($c): string => (string) $c)->all();
            if ($current !== []) {
                $added = array_values(array_diff($cells, $current));
                $removed = array_values(array_diff($current, $cells));
                $change = ['cells_added' => count($added), 'cells_removed' => count($removed), 'added_cells' => $added, 'removed_cells' => $removed];
            }
        }

        $inside = array_flip($cells);

        return [
            'geometry' => $shape->toGeoJson(),
            'cells' => $cells,
            'cell_count' => count($cells),
            'resolution' => $this->cells->resolution(),
            'vertex_count' => $shape->vertexCount(),
            'overlaps' => $this->overlaps($cityId, $cells, $zone?->getKey()),
            'change' => $change,
            // Decided the way ordering decides it: by the point's cell, not the drawn line.
            'points' => array_map(function (array $p) use ($inside): array {
                $lat = (float) $p['lat'];
                $lng = (float) $p['lng'];

                return ['lat' => $lat, 'lng' => $lng, 'inside' => isset($inside[$this->cells->cellAt($lat, $lng)])];
            }, $points),
        ];
    }

    /** @param  list<string>  $cells */
    private function newVersion(DeliveryZone $zone, ZoneGeometry $shape, array $cells, ?string $note, User $by): DeliveryZoneVersion
    {
        $number = (int) DeliveryZoneVersion::query()->where('delivery_zone_id', $zone->getKey())->max('version') + 1;

        return DeliveryZoneVersion::create([
            'delivery_zone_id' => $zone->getKey(),
            'version' => $number,
            'status' => 'draft',
            'geometry' => $shape->toGeoJson(),
            'h3_resolution' => $this->cells->resolution(),
            'cells' => $cells,
            'cell_count' => count($cells),
            'note' => $note,
            'created_by' => $by->id,
        ]);
    }
}
