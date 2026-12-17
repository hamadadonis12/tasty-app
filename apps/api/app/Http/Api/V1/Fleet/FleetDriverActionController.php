<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Audit\AuditLogger;
use App\Application\Drivers\Fleets;
use App\Application\Realtime\EventBus;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\FleetMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a fleet does to its own drivers (docs/fleet/README.md): bring in a
 * new sign-up, pause, resume, let go, and send them a message.
 */
final class FleetDriverActionController extends Controller
{
    public function __construct(private readonly Fleets $fleets) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['phone' => ['required', 'string', 'max:32']]);
        /** @var FleetMember $member */
        $member = $request->attributes->get('fleet_member');

        $driver = $this->fleets->claimNewDriver($member->fleet, $validated['phone'], $request->user());

        return ApiResponse::data(['driver_id' => $driver->public_id, 'name' => $driver->user?->name], status: 201);
    }

    public function pause(Request $request, string $driver): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $model = $this->fleets->pause($this->driver($request, $driver), $validated['reason'], $request->user());

        return ApiResponse::data(['driver_id' => $model->public_id, 'paused' => true]);
    }

    public function resume(Request $request, string $driver): JsonResponse
    {
        $model = $this->fleets->resume($this->driver($request, $driver), $request->user());

        return ApiResponse::data(['driver_id' => $model->public_id, 'paused' => false]);
    }

    public function release(Request $request, string $driver): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->fleets->release($this->driver($request, $driver), $validated['reason'], $request->user());

        return ApiResponse::noContent();
    }

    /**
     * A message from the fleet to some or all of its drivers, in their app
     * inbox and as a push. The fleet's own words, shown as written.
     */
    public function message(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'min:2', 'max:300'],
            'driver_ids' => ['nullable', 'array', 'max:500'],
            'driver_ids.*' => ['uuid'],
        ]);

        /** @var FleetMember $member */
        $member = $request->attributes->get('fleet_member');
        $drivers = Driver::query()->where('fleet_partner_id', $member->fleet_partner_id)
            ->when(! empty($validated['driver_ids']), fn ($q) => $q->whereIn('public_id', $validated['driver_ids']))
            ->pluck('user_id');

        $bus = app(EventBus::class);
        foreach ($drivers as $userId) {
            $bus->notify((int) $userId, 'driver', [EventBus::translatable(':fleet'), EventBus::translatable(':message')], [
                'fleet' => (string) $member->fleet?->name,
                'message' => trim($validated['text']),
            ], ['type' => 'fleet.message']);
        }

        app(AuditLogger::class)->record('fleet.message.sent', $member->fleet, $request->user(), after: [
            'recipients' => $drivers->count(),
            'text' => trim($validated['text']),
        ]);

        return ApiResponse::data(['sent_to' => $drivers->count()]);
    }

    private function driver(Request $request, string $publicId): Driver
    {
        return $this->fleets->driverOf((int) $request->attributes->get('fleet_id'), $publicId);
    }
}
