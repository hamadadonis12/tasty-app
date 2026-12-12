<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Zones\ZoneEditor;
use App\Application\Zones\ZoneImpact;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "What would this shape do?" for the zone drawing tool (enterprise gaps
 * A4): the map cells, overlaps with other zones, the saved addresses and
 * branches inside, what an edit adds and removes, and whether test points
 * (a customer's address, a landmark) would be served. Nothing is saved.
 */
final class ZonePreviewController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly ZoneEditor $zones, private readonly ZoneImpact $impact) {}

    public function preview(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate([
            'geometry' => ['required', 'array'],
            'city_id' => ['required_without:zone_id', 'nullable', 'uuid'],
            'zone_id' => ['nullable', 'uuid'],
            'points' => ['nullable', 'array', 'max:50'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $zone = isset($validated['zone_id'])
            ? DeliveryZone::query()->where('public_id', $validated['zone_id'])->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound))
            : null;
        $cityId = $zone !== null
            ? (int) $zone->getAttribute('city_id')
            : (int) City::query()->where('public_id', $validated['city_id'])
                ->firstOr(fn () => throw DomainException::of(ErrorCode::ValidationFailed, ['city_id' => [__('That city does not exist.')]]))->getKey();

        $preview = $this->zones->preview($validated['geometry'], $cityId, $zone, array_values($validated['points'] ?? []));
        $reach = $this->impact->forCells($preview['cells'], $cityId, $preview['change']['removed_cells'] ?? []);

        return ApiResponse::data([
            'geometry' => $preview['geometry'],
            'cell_count' => $preview['cell_count'],
            'resolution' => $preview['resolution'],
            'vertex_count' => $preview['vertex_count'],
            'overlaps' => $preview['overlaps'],
            'change' => $preview['change'] === null ? null : [
                'cells_added' => $preview['change']['cells_added'],
                'cells_removed' => $preview['change']['cells_removed'],
                'addresses_lost' => $reach['addresses']['lost'],
            ],
            'points' => $preview['points'],
            'addresses' => [
                'count' => $reach['addresses']['count'],
                'by_commune' => $reach['addresses']['by_commune'],
                'sample' => $reach['addresses']['sample'],
            ],
            'branches' => $reach['branches'],
        ]);
    }

    /** Who the zone's cells in use reach today, and the fee it charges. */
    public function impact(Request $request, string $zone): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $model = DeliveryZone::query()->where('public_id', $zone)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $cells = DeliveryZoneCell::query()->where('delivery_zone_id', $model->getKey())->pluck('h3_cell')->map(fn ($c): string => (string) $c)->all();
        $reach = $this->impact->forCells($cells, (int) $model->getAttribute('city_id'));

        return ApiResponse::data([
            'cell_count' => count($cells),
            'addresses' => [
                'count' => $reach['addresses']['count'],
                'by_commune' => $reach['addresses']['by_commune'],
                'sample' => $reach['addresses']['sample'],
            ],
            'branches' => $reach['branches'],
            'fee_rule' => $this->impact->feeRule($model),
        ]);
    }
}
