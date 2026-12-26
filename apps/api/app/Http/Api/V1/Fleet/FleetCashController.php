<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Realtime\EventBus;
use App\Application\Settlements\FleetCash;
use App\Domain\Drivers\FleetRoster;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A fleet records cash one of its drivers gave it (docs/fleet/README.md).
 * The driver's balance goes down; the fleet now holds the cash for TastyLife.
 */
final class FleetCashController extends Controller
{
    public function store(Request $request, string $driver, FleetCash $cash, FleetRoster $roster): JsonResponse
    {
        $validated = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'currency' => ['required', Rule::in(['CDF', 'USD'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $fleetId = (int) $request->attributes->get('fleet_id');
        $driverId = $roster->driverIdIn($fleetId, $driver) ?? throw DomainException::of(ErrorCode::NotFound);

        $entry = $cash->receiveFromDriver($fleetId, $driverId, (int) $validated['amount_minor'], $validated['currency'], $request->user(), $validated['note'] ?? null);

        // The driver sees in the app that the company recorded it.
        $roster->tellDriver($driverId, EventBus::translatable('Your company recorded :amount :currency handed in.'), [
            'amount' => number_format($entry->amount_minor / 100, 0, ',', ' '),
            'currency' => (string) $entry->currency,
        ], 'fleet.cash_received');

        return ApiResponse::data([
            'amount_minor' => $entry->amount_minor,
            'currency' => $entry->currency,
            'fleet_holds_minor' => $cash->heldIn($fleetId, (string) $entry->currency),
        ], status: 201);
    }
}
