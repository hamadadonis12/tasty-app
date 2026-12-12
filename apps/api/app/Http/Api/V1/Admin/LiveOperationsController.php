<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Reporting\LiveOperationsBoard;
use App\Domain\Accounts\Permission;
use App\Domain\Drivers\VehicleType;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * The live operations map (close-out): orders in progress, online drivers,
 * and which orders are late.
 *
 * Seeing the orders needs the delivery permission. Drivers' positions need
 * the separate live-location permission, exactly as on the drivers page:
 * without it the map still shows the orders and the driver counts, and says
 * the positions are hidden. Watching positions is written to the audit log
 * once per administrator per ten minutes, sharing the drivers page's entry.
 * An administrator limited to cities sees only those cities (tracker B1).
 */
final class LiveOperationsController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly LiveOperationsBoard $board,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryView);

        $validated = $request->validate([
            'city' => ['nullable', 'uuid'],
            'stage' => ['nullable', Rule::in(array_keys(LiveOperationsBoard::STAGE_GROUPS))],
            'late_only' => ['nullable', 'boolean'],
            'vehicle' => ['nullable', Rule::enum(VehicleType::class)],
        ]);

        $positions = (bool) $request->user()->hasPermissionTo(Permission::AdminDriverLiveLocation->value);

        if ($positions && Cache::add('audit:live-map:'.$request->user()?->getAuthIdentifier(), true, now()->addMinutes(10))) {
            $this->audit->record('drivers.live_location.view', actor: $request->user());
        }

        $snapshot = $this->board->snapshot([
            'city' => $validated['city'] ?? null,
            'stage' => $validated['stage'] ?? null,
            'late_only' => $request->boolean('late_only'),
            'vehicle' => $validated['vehicle'] ?? null,
        ], $positions, $this->adminCityIds());

        return ApiResponse::data($snapshot + [
            'driver_positions_hidden' => ! $positions,
            'no_driver_after_minutes' => LiveOperationsBoard::NO_DRIVER_AFTER_MINUTES,
        ]);
    }
}
