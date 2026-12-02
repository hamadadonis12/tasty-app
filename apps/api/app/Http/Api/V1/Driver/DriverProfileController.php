<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Domain\Providers\H3Index;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Resources\DriverResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DriverProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::data(DriverResource::make($this->driver($request)));
    }

    /**
     * Go online or offline.
     */
    public function availability(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'online' => ['required', 'boolean'],
        ]);

        $driver = $this->driver($request);

        // KYC is checked here as well as in dispatch, so an unverified driver
        // is told why rather than going online and silently never being
        // offered anything.
        if ($validated['online'] && ! $driver->kyc_status->permitsWork()) {
            return ApiResponse::error(
                ErrorCode::KycNotApproved,
                ['kyc_status' => $driver->kyc_status->value],
                $driver->kyc_status->driverFacingMessage(),
            );
        }

        $driver->forceFill([
            'availability' => $validated['online'] ? 'online' : 'offline',
            'last_online_at' => $validated['online'] ? now() : $driver->last_online_at,
            // Going online starts the fairness clock; going offline stops it.
            'idle_since' => $validated['online'] ? ($driver->idle_since ?? now()) : null,
        ])->save();

        return ApiResponse::data(DriverResource::make($driver->fresh()->load('currentLocation')));
    }

    /**
     * Record a position fix.
     */
    public function location(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'recorded_at' => ['nullable', 'date'],
        ]);

        $driver = $this->driver($request);

        $recordedAt = isset($validated['recorded_at']) ? now()->parse($validated['recorded_at']) : now();

        // A fix cannot be dated into the future. Accepting one would let a
        // device keep itself permanently "fresh" and stay dispatchable while
        // its real position went stale.
        if ($recordedAt->isFuture()) {
            $recordedAt = now();
        }

        $attributes = [
            'lat' => $validated['lat'],
            'lng' => $validated['lng'],
            // Derived server-side. The cell decides which orders a driver is
            // considered for, so it is never taken from the client.
            'h3_cell' => app(H3Index::class)->latLngToCell(
                (float) $validated['lat'],
                (float) $validated['lng'],
                (int) config('dispatch.h3.resolution'),
            ),
            'accuracy_m' => $validated['accuracy_m'] ?? null,
            'recorded_at' => $recordedAt,
        ];

        $location = DB::transaction(function () use ($driver, $attributes, $recordedAt): DriverLocation {
            // Every fix is history, in the day-partitioned table.
            DB::table('driver_location_history')->insert($attributes + [
                'driver_id' => $driver->id,
                'created_at' => now(),
            ]);

            $current = DriverLocation::whereKey($driver->current_location_id)->lockForUpdate()->first();

            if ($current === null) {
                $current = DriverLocation::create($attributes + ['driver_id' => $driver->id]);
                $driver->forceFill(['current_location_id' => $current->id])->save();

                return $current;
            }

            /*
             * Only forwards in time.
             *
             * A phone that lost signal sends its buffered fixes late, oldest
             * first. Each used to become the driver's "current" position, so a
             * reconnecting rider jumped back to where they were ten minutes
             * ago - and dispatch offered them orders near a place they had
             * left. Late fixes are still kept as history; they just do not
             * overwrite a newer one.
             */
            if ($recordedAt->gte($current->recorded_at)) {
                $current->update($attributes);
            }

            return $current;
        });

        return ApiResponse::data([
            'recorded_at' => $location->recorded_at->toIso8601String(),
            'h3_cell' => $location->h3_cell,
            'is_fresh' => $location->isFresh(),
        ]);
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}
