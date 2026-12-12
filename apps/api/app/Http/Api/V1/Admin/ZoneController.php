<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Zones\ZoneEditor;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\City;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The zone drawing tool (enterprise gaps A4): delivery zones per city, their
 * drawn shapes and version history, switching them on and off, and which
 * branches deliver within them. The preview of who a shape reaches is
 * ZonePreviewController. Needs admin.city.manage, like the rest of a city's
 * set-up.
 */
final class ZoneController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly ZoneEditor $zones) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate(['city_id' => ['nullable', 'uuid']]);

        $zones = DeliveryZone::query()->with('city:id,public_id,name')
            ->withCount('cells')
            ->when(isset($validated['city_id']), fn ($q) => $q->whereHas('city', fn ($c) => $c->where('public_id', $validated['city_id'])))
            ->orderBy('name')->get();

        $versions = DeliveryZoneVersion::query()->whereIn('delivery_zone_id', $zones->modelKeys())
            ->selectRaw("delivery_zone_id, max(version) as latest, max(case when status = 'active' then version end) as in_use")
            ->groupBy('delivery_zone_id')->toBase()->get()->keyBy('delivery_zone_id');
        $branchCounts = Branch::query()->whereIn('delivery_zone_id', $zones->modelKeys())
            ->selectRaw('delivery_zone_id, count(*) as n')->groupBy('delivery_zone_id')->toBase()->pluck('n', 'delivery_zone_id');

        return ApiResponse::data([
            'zones' => $zones->map(function (DeliveryZone $z) use ($versions, $branchCounts): array {
                $v = $versions->get($z->getKey());

                return [
                    'id' => (string) $z->public_id,
                    'name' => (string) $z->name,
                    'active' => (bool) $z->active,
                    'city' => self::city($z->city),
                    'cell_count' => (int) $z->getAttribute('cells_count'),
                    'branch_count' => (int) ($branchCounts[$z->getKey()] ?? 0),
                    'version_in_use' => $v?->in_use === null ? null : (int) $v->in_use,
                    'latest_version' => $v?->latest === null ? null : (int) $v->latest,
                    // Zones made before the drawing tool have cells but no drawn shape.
                    'drawn' => $v !== null,
                ];
            })->values()->all(),
            'cities' => City::query()->orderByDesc('is_default')->orderBy('name')->get()
                ->map(fn (City $c): array => self::city($c) + [
                    'active' => (bool) $c->getAttribute('active'),
                    'centre' => self::cityCentre($c),
                ])->values()->all(),
        ]);
    }

    public function show(Request $request, string $zone): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $model = $this->zone($zone);

        return ApiResponse::data($this->present($model));
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'city_id' => ['required', 'uuid'],
            'geometry' => ['required', 'array'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $city = City::query()->where('public_id', $validated['city_id'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::ValidationFailed, ['city_id' => [__('That city does not exist.')]]));

        $zone = $this->zones->create($validated['name'], $city, $validated['geometry'], $validated['note'] ?? null, $request->user());

        return ApiResponse::data($this->present($zone), status: 201);
    }

    /** Rename a zone. */
    public function update(Request $request, string $zone): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $model = $this->zone($zone);

        $this->zones->rename($model, $validated['name'], $request->user());

        return ApiResponse::data($this->present($model));
    }

    /** Save an edited shape as a new draft version. Customers see no change yet. */
    public function storeVersion(Request $request, string $zone): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate([
            'geometry' => ['required', 'array'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $model = $this->zone($zone);

        $this->zones->saveVersion($model, $validated['geometry'], $validated['note'] ?? null, $request->user());

        return ApiResponse::data($this->present($model), status: 201);
    }

    /** Put a version in use and switch the zone on. */
    public function activate(Request $request, string $zone, string $version): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $model = $this->zone($zone);
        $row = DeliveryZoneVersion::query()->where('public_id', $version)->where('delivery_zone_id', $model->getKey())
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $this->zones->activate($model, $row, $request->user(), $validated['reason'] ?? null);

        return ApiResponse::data($this->present($model->refresh()));
    }

    public function deactivate(Request $request, string $zone): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $model = $this->zone($zone);

        $this->zones->deactivate($model, $request->user(), $validated['reason'] ?? null);

        return ApiResponse::data($this->present($model->refresh()));
    }

    /** Exactly which branches deliver within this zone. */
    public function branches(Request $request, string $zone): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate([
            'branch_ids' => ['present', 'array', 'max:500'],
            'branch_ids.*' => ['uuid', 'distinct'],
        ]);
        $model = $this->zone($zone);

        $result = $this->zones->setBranches($model, array_values($validated['branch_ids']), $request->user());

        return ApiResponse::data($this->present($model) + ['changed' => $result]);
    }

    /**
     * Every zone's shape in use (or its latest draft when none is in use) as
     * one GeoJSON FeatureCollection, for a GIS tool or a backup. One zone
     * with ?zone=<id>.
     */
    public function export(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate(['city_id' => ['nullable', 'uuid'], 'zone' => ['nullable', 'uuid']]);

        $zones = DeliveryZone::query()->with('city:id,public_id,name,code')
            ->when(isset($validated['city_id']), fn ($q) => $q->whereHas('city', fn ($c) => $c->where('public_id', $validated['city_id'])))
            ->when(isset($validated['zone']), fn ($q) => $q->where('public_id', $validated['zone']))
            ->orderBy('name')->get();

        $features = [];
        foreach ($zones as $zone) {
            $version = $this->shown($zone);
            if ($version === null) {
                continue;
            }

            $features[] = [
                'type' => 'Feature',
                'geometry' => $version->geometry,
                'properties' => [
                    'id' => (string) $zone->public_id,
                    'name' => (string) $zone->name,
                    'city' => $zone->city?->getAttribute('code'),
                    'active' => (bool) $zone->active,
                    'version' => $version->version,
                    'version_status' => $version->status,
                    'h3_resolution' => $version->h3_resolution,
                    'cell_count' => $version->cell_count,
                ],
            ];
        }

        return response()->json(['type' => 'FeatureCollection', 'features' => $features])
            ->header('Content-Disposition', 'attachment; filename="delivery-zones.geojson"');
    }

    /** @return array<string, mixed> */
    private function present(DeliveryZone $zone): array
    {
        $zone->loadMissing('city:id,public_id,name');
        $versions = DeliveryZoneVersion::query()->where('delivery_zone_id', $zone->getKey())
            ->with(['creator:id,name', 'activator:id,name'])->orderByDesc('version')
            ->get(['id', 'public_id', 'delivery_zone_id', 'version', 'status', 'h3_resolution', 'cell_count', 'note', 'created_by', 'activated_by', 'activated_at', 'created_at']);
        $inUse = $versions->firstWhere('status', 'active');
        $latest = $versions->first();
        $geometries = DeliveryZoneVersion::query()->whereIn('id', array_filter([$inUse?->getKey(), $latest?->getKey()]))
            ->pluck('geometry', 'id');

        return [
            'id' => (string) $zone->public_id,
            'name' => (string) $zone->name,
            'active' => (bool) $zone->active,
            'city' => self::city($zone->city),
            'centre' => $zone->city instanceof City ? self::cityCentre($zone->city) : null,
            'cell_count' => $zone->cells()->count(),
            'version_in_use' => $inUse === null ? null : [
                'id' => (string) $inUse->public_id, 'version' => $inUse->version,
                'geometry' => self::geometry($geometries->get($inUse->getKey())),
            ],
            'latest_version' => $latest === null ? null : [
                'id' => (string) $latest->public_id, 'version' => $latest->version, 'status' => $latest->status,
                'geometry' => self::geometry($geometries->get($latest->getKey())),
            ],
            'history' => $versions->map(fn (DeliveryZoneVersion $v): array => [
                'id' => (string) $v->public_id,
                'version' => $v->version,
                'status' => $v->status,
                'cell_count' => $v->cell_count,
                'h3_resolution' => $v->h3_resolution,
                'note' => $v->note,
                'saved_by' => $v->creator?->getAttribute('name'),
                'saved_at' => $v->created_at?->toIso8601String(),
                'activated_by' => $v->activator?->getAttribute('name'),
                'activated_at' => $v->activated_at?->toIso8601String(),
            ])->values()->all(),
            // Every branch of the city, and the zone it uses now, for the branch picker.
            'branches' => Branch::query()->where('city_id', $zone->getAttribute('city_id'))
                ->with(['restaurant:id,name', 'deliveryZone:id,public_id,name'])->orderBy('name')->limit(1000)->get()
                ->map(fn (Branch $b): array => [
                    'id' => (string) $b->public_id,
                    'name' => (string) $b->name,
                    'restaurant' => $b->restaurant?->getAttribute('name'),
                    'lat' => (float) $b->lat,
                    'lng' => (float) $b->lng,
                    'status' => (string) $b->status,
                    'in_this_zone' => (int) $b->getAttribute('delivery_zone_id') === (int) $zone->getKey(),
                    'zone_name' => $b->deliveryZone?->name,
                ])->values()->all(),
        ];
    }

    private function shown(DeliveryZone $zone): ?DeliveryZoneVersion
    {
        return DeliveryZoneVersion::query()->where('delivery_zone_id', $zone->getKey())
            ->orderByRaw("status = 'active' desc")->orderByDesc('version')->first();
    }

    private function zone(string $publicId): DeliveryZone
    {
        return DeliveryZone::query()->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return ?array{id: string, name: string} */
    private static function city(?City $city): ?array
    {
        return $city === null ? null : ['id' => (string) $city->getAttribute('public_id'), 'name' => (string) $city->getAttribute('name')];
    }

    /**
     * Where to centre the map for a city: the middle of its branches, else
     * Kinshasa (where TastyLife starts).
     *
     * @return array{lat: float, lng: float}
     */
    private static function cityCentre(City $city): array
    {
        $row = Branch::query()->where('city_id', $city->getKey())->selectRaw('avg(lat) as lat, avg(lng) as lng')->toBase()->first();

        return $row !== null && $row->lat !== null
            ? ['lat' => round((float) $row->lat, 6), 'lng' => round((float) $row->lng, 6)]
            : ['lat' => -4.3217, 'lng' => 15.3125];
    }

    /** @return ?array<string, mixed> */
    private static function geometry(mixed $stored): ?array
    {
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        return is_array($stored) ? $stored : null;
    }
}
