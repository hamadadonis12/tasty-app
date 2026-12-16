<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Settlements\FleetCash;
use App\Domain\Accounts\Permission;
use App\Domain\Drivers\FleetRoster;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The cash a fleet partner holds for TastyLife, and recording what it hands
 * in (docs/fleet/README.md). Needs both the fleet and the finance permission
 * to record a hand-in, like a driver's.
 */
final class FleetCashController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly FleetCash $cash) {}

    public function show(Request $request, string $fleet): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $id = $this->fleetId($fleet);

        return ApiResponse::data([
            'held' => collect($this->cash->heldBy($id))->map(fn (int $m, string $c): array => ['currency' => $c, 'held_minor' => $m])->values()->all(),
            'recent' => $this->cash->recent($id),
        ]);
    }

    public function store(Request $request, string $fleet): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'currency' => ['required', Rule::in(['CDF', 'USD'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $id = $this->fleetId($fleet);
        $this->cash->handIn($id, (int) $validated['amount_minor'], $validated['currency'], $request->user(), $validated['note'] ?? null);

        return ApiResponse::data(['held_minor' => $this->cash->heldIn($id, $validated['currency']), 'currency' => $validated['currency']], status: 201);
    }

    /** The fleet's id, asked of Drivers, which owns fleets. */
    private function fleetId(string $publicId): int
    {
        return app(FleetRoster::class)->fleetIdOf($publicId) ?? throw DomainException::of(ErrorCode::NotFound);
    }
}
