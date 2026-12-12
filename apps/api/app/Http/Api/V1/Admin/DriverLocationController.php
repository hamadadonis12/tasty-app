<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Watching drivers move, for operations.
 *
 * Behind its own permission rather than the general driver-roster one.
 * Continuous observation of where a person is during their working day is a
 * different thing from seeing that they are on shift, and most administrators
 * have no reason to do it - so the permission is not in any default role's
 * set, it is granted deliberately, and each look is written to the audit log.
 *
 * Returns the current position only. This is not an endpoint for replaying
 * where somebody has been.
 */
final class DriverLocationController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(private readonly AuditLogger $audit) {}

    /** Every online driver's latest position. */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverLiveLocation);

        // Only the administrator's cities (tracker B1).
        $drivers = $this->inAdminCities(Driver::where('availability', 'online'), 'city_id')
            ->with(['user:id,name', 'currentLocation', 'activeVehicle'])
            ->get();

        /*
         * Once per administrator per ten minutes (audit AP-01). The live map
         * refreshes every few seconds, and an entry per refresh buried every
         * other action in the audit log. Who watched, and when they started,
         * is what an investigation needs.
         */
        if (Cache::add('audit:live-map:'.$request->user()?->getAuthIdentifier(), true, now()->addMinutes(10))) {
            $this->audit->record('drivers.live_location.view', actor: $request->user());
        }

        return ApiResponse::data(
            $drivers->map(fn (Driver $driver): array => $this->position($driver))->values()->all()
        );
    }

    public function show(Request $request, string $driver): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverLiveLocation);

        $model = $this->inAdminCities(Driver::where('public_id', $driver), 'city_id')
            ->with(['user:id,name', 'currentLocation', 'activeVehicle'])
            ->first();

        if ($model === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $this->audit->record('drivers.live_location.view', subject: $model, actor: $request->user());

        return ApiResponse::data($this->position($model));
    }

    private function position(Driver $driver): array
    {
        $location = $driver->currentLocation;

        return [
            'driver_id' => $driver->public_id,
            'name' => $driver->user?->name,
            'availability' => $driver->availability,
            'vehicle_type' => $driver->activeVehicle?->type,
            'location' => $location === null ? null : [
                'lat' => (float) $location->lat,
                'lng' => (float) $location->lng,
                'accuracy_m' => $location->accuracy_m,
                'recorded_at' => $location->recorded_at->toIso8601String(),
                // So the map can grey out a driver whose phone stopped
                // reporting rather than drawing a stale position as live.
                'age_seconds' => $location->recorded_at->diffInSeconds(now()),
            ],
        ];
    }
}
