<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Drivers\DocumentExpiry;
use App\Application\Drivers\DriverAgreements;
use App\Application\Drivers\FleetShiftPlanner;
use App\Application\Drivers\OnlineSessions;
use App\Application\Realtime\EventBus;
use App\Domain\Providers\H3Index;
use App\Domain\Shared\ErrorCode;
use App\Events\DriverLocationMocked;
use App\Events\DriverMoved;
use App\Http\Api\V1\Resources\DriverResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverLocation;
use Carbon\CarbonInterface;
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

        // A required document has expired (audit G-121): said plainly, rather
        // than letting them sit online and never be offered anything.
        $expired = $validated['online'] ? app(DocumentExpiry::class)->expiredRequired($driver) : [];

        if ($expired !== []) {
            return ApiResponse::error(
                ErrorCode::Forbidden,
                ['hint' => 'document_expired', 'expired' => $expired],
                __('A required document has expired. Upload the renewed one; you can go online again once it is approved.'),
            );
        }

        // The driver agreement in force must have been accepted (tracker
        // G-121): a new version asks everyone again.
        if ($validated['online'] && app(DriverAgreements::class)->mustAccept($driver)) {
            return ApiResponse::error(
                ErrorCode::Forbidden,
                // A flag rather than a hint: the app shows the hint as text.
                ['agreement_required' => true, 'version' => app(DriverAgreements::class)->inForce()?->version],
                __('Read and accept the driver terms before going online.'),
            );
        }

        $driver->forceFill([
            'availability' => $validated['online'] ? 'online' : 'offline',
            'last_online_at' => $validated['online'] ? now() : $driver->last_online_at,
            // Going online starts the fairness clock; going offline stops it.
            'idle_since' => $validated['online'] ? ($driver->idle_since ?? now()) : null,
        ])->save();

        // Online time (enterprise gaps B2): a stretch starts or ends here.
        if ($validated['online']) {
            app(OnlineSessions::class)->open((int) $driver->getKey());
        } else {
            app(OnlineSessions::class)->close((int) $driver->getKey(), OnlineSessions::WENT_OFFLINE);
        }

        // Going online during a booked shift checks the driver in (portal redesign).
        if ($validated['online']) {
            app(FleetShiftPlanner::class)->checkIn($driver);
        }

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
            // The phone's own flag for a position made up by a mock-location
            // app (Android's isMock). Optional; older apps do not send it.
            'is_mocked' => ['sometimes', 'boolean'],
            // iOS 15+: the position was simulated by software (Xcode, or a
            // tool that fakes the GPS) (enterprise gaps B4). Optional.
            'is_simulated' => ['sometimes', 'boolean'],
        ]);

        $driver = $this->driver($request);

        $recordedAt = isset($validated['recorded_at']) ? now()->parse($validated['recorded_at']) : now();

        /*
         * A fix cannot be dated into the future. Accepting one would let a
         * device keep itself permanently "fresh" and stay dispatchable while
         * its real position went stale. A clock a little fast is pulled back
         * to now; one far ahead is refused outright and not kept (audit
         * G-151), since nothing it says about time can be trusted.
         */
        $fromTheFuture = $recordedAt->gt(now()->addSeconds((int) config('dispatch.location_future_tolerance_seconds', 120)));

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

        $rejected = null;

        /*
         * A fix more than half an hour old is not kept at all (audit NF-045).
         * Older fixes fell outside the daily history and escaped the limit on
         * how long positions are kept; a phone's buffer after a signal gap is
         * minutes, not hours.
         */
        $tooOld = $recordedAt->lt(now()->subMinutes(30));

        /*
         * Checks that need no earlier position (audit G-151): a fix made up
         * by a mock-location app, the 0,0 "no position" some phones send, or
         * one too vague to dispatch on. Kept as history, never the driver's
         * position - including their first one of the day.
         */
        $mockSource = match (true) {
            (bool) ($validated['is_mocked'] ?? false) => 'android_mock',
            (bool) ($validated['is_simulated'] ?? false) => 'ios_simulated',
            default => null,
        };

        $unusable = match (true) {
            $mockSource !== null => 'mocked_location',
            abs((float) $validated['lat']) < 0.0001 && abs((float) $validated['lng']) < 0.0001 => 'no_position',
            $attributes['accuracy_m'] !== null && $attributes['accuracy_m'] > (int) config('dispatch.location_max_accuracy_m', 300) => 'too_inaccurate',
            default => null,
        };

        $location = DB::transaction(function () use ($driver, $attributes, $recordedAt, $tooOld, $fromTheFuture, $unusable, &$rejected): ?DriverLocation {
            /*
             * The driver row is locked first (audit NF-060): two first reports
             * arriving together each saw no current position and each created
             * one. Now the second waits, then finds the first.
             */
            $locked = Driver::whereKey($driver->id)->lockForUpdate()->firstOrFail();

            $current = DriverLocation::whereKey($locked->current_location_id)->lockForUpdate()->first()
                ?? DriverLocation::where('driver_id', $driver->id)->lockForUpdate()->first();

            if ($tooOld || $fromTheFuture) {
                $rejected = $tooOld ? 'too_old' : 'from_the_future';

                return $current;
            }

            // Every fix is history, in the day-partitioned table.
            DB::table('driver_location_history')->insert($attributes + [
                'driver_id' => $driver->id,
                'created_at' => now(),
            ]);

            if ($unusable !== null) {
                $rejected = $unusable;

                return $current;
            }

            if ($current === null) {
                $current = DriverLocation::create($attributes + ['driver_id' => $driver->id]);
                $locked->forceFill(['current_location_id' => $current->id])->save();
                $driver->setAttribute('current_location_id', $current->id);

                return $current;
            }

            if ((int) $locked->current_location_id !== (int) $current->id) {
                $locked->forceFill(['current_location_id' => $current->id])->save();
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
            $rejected = $recordedAt->lt($current->recorded_at)
                ? 'older_than_current'
                : self::implausible($attributes, $current, $recordedAt);

            if ($rejected === null) {
                $current->update($attributes);
            }

            return $current;
        });

        // Counted by the risk rules; enough of them flag the driver (B4).
        if ($mockSource !== null) {
            event(new DriverLocationMocked((int) $driver->id, (int) $driver->user_id, $mockSource));
        }

        // The driver is somewhere new: Fulfilment checks whether that is
        // close to a customer's door (plan D1), and the customer's tracking
        // map moves now, not at its next check. Saved fixes only.
        if ($rejected === null && $location !== null) {
            event(new DriverMoved((int) $driver->id, (float) $location->lat, (float) $location->lng));
            app(EventBus::class)->driverMoved((int) $driver->id);
        }

        return ApiResponse::data([
            'recorded_at' => $location?->recorded_at->toIso8601String(),
            'h3_cell' => $location?->h3_cell,
            'is_fresh' => $location?->isFresh() ?? false,
            // Whether this fix became the driver's position, and if not why
            // (audit G-151). History keeps it either way.
            'accepted' => $rejected === null,
            'rejected_because' => $rejected,
        ]);
    }

    /**
     * Why a fix should not move the driver, or null when it is fine.
     *
     * @param  array<string, mixed>  $fix
     */
    private static function implausible(array $fix, DriverLocation $current, CarbonInterface $at): ?string
    {
        $km = self::kilometres(
            (float) $current->lat, (float) $current->lng,
            (float) $fix['lat'], (float) $fix['lng'],
        );

        // Under a kilometre is GPS wobble or a short ride, whatever the clock says.
        if ($km < 1.0) {
            return null;
        }

        $hours = max(1, abs($at->diffInSeconds($current->recorded_at))) / 3600;

        return $km / $hours > (float) config('dispatch.location_max_speed_kmh', 150) ? 'implausible_jump' : null;
    }

    private static function kilometres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $rad = M_PI / 180;
        $a = sin(($lat2 - $lat1) * $rad / 2) ** 2
            + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lng2 - $lng1) * $rad / 2) ** 2;

        return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}
