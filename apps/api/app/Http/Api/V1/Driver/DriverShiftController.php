<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Drivers\DriverShifts;
use App\Application\Drivers\FleetShiftPlanner;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverShiftRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The shifts a fleet partner booked for its driver (docs/fleet/README.md),
 * so the driver sees them in the app: the one going on now and the next
 * seven days. A TastyLife driver gets an empty answer with no fleet.
 */
final class DriverShiftController extends Controller
{
    public function __construct(private readonly DriverShifts $shifts) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');

        return ApiResponse::data($this->shifts->forDriver($driver) + [
            'requests' => app(FleetShiftPlanner::class)->forDriver($driver),
        ]);
    }

    /** The driver asks the company to swap a shift or for a day off (portal redesign). */
    public function ask(Request $request, FleetShiftPlanner $planner): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in([DriverShiftRequest::SWAP, DriverShiftRequest::DAY_OFF])],
            'shift_id' => ['required_if:kind,swap', 'nullable', 'uuid'],
            'day' => ['required_if:kind,day_off', 'nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');

        $made = $planner->ask($driver, $validated['kind'], $validated['shift_id'] ?? null, $validated['day'] ?? null, $validated['note'] ?? null);

        return ApiResponse::data($planner->requestRow($made->load('shift')), status: 201);
    }

    /** The driver takes back a request the company has not answered yet. */
    public function withdraw(Request $request, string $shiftRequest, FleetShiftPlanner $planner): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');
        $model = DriverShiftRequest::query()->where('driver_id', $driver->id)->where('public_id', $shiftRequest)
            ->where('status', DriverShiftRequest::PENDING)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $model->forceFill(['status' => DriverShiftRequest::WITHDRAWN])->save();

        return ApiResponse::data($planner->requestRow($model->load('shift')));
    }
}
