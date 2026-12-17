<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Drivers\DriverShifts;
use App\Application\Drivers\Fleets;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DriverShift;
use App\Models\FleetMember;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The fleet's shifts: the day's board, booking, cancelling, and hourly targets. */
final class FleetShiftController extends Controller
{
    public function __construct(private readonly DriverShifts $shifts) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $member = $this->member($request);
        $tz = (string) ($member->fleet?->city?->getAttribute('timezone') ?? config('app.timezone'));

        return ApiResponse::data($this->shifts->board($member->fleet, $validated['date'] ?? CarbonImmutable::now($tz)->toDateString()));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'driver_id' => ['required', 'uuid'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
        ]);
        $member = $this->member($request);
        $driver = app(Fleets::class)->driverOf((int) $member->fleet_partner_id, $validated['driver_id']);

        $shift = $this->shifts->book($member->fleet, $driver, CarbonImmutable::parse($validated['starts_at']), CarbonImmutable::parse($validated['ends_at']), $request->user());

        return ApiResponse::data([
            'id' => $shift->public_id,
            'starts_at' => $shift->starts_at->toIso8601String(),
            'ends_at' => $shift->ends_at->toIso8601String(),
        ], status: 201);
    }

    public function destroy(Request $request, string $shift): JsonResponse
    {
        $model = DriverShift::query()->where('fleet_partner_id', (int) $request->attributes->get('fleet_id'))->where('public_id', $shift)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $this->shifts->cancel($model, $request->user());

        return ApiResponse::noContent();
    }

    /** Replace the drivers wanted per hour, for the days given (ISO 1-7). */
    public function targets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'targets' => ['required', 'array', 'min:1', 'max:7'],
            'targets.*' => ['array', 'size:24'],
            'targets.*.*' => ['integer', 'min:0', 'max:500'],
        ]);

        $byWeekday = [];
        foreach ($validated['targets'] as $weekday => $hours) {
            if (! is_numeric($weekday) || (int) $weekday < 1 || (int) $weekday > 7) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['targets' => [__('Days are numbered 1 (Monday) to 7 (Sunday).')]]);
            }
            $byWeekday[(int) $weekday] = array_map('intval', array_values($hours));
        }

        $this->shifts->setTargets($this->member($request)->fleet, $byWeekday, $request->user());

        return ApiResponse::data(['saved' => array_keys($byWeekday)]);
    }

    private function member(Request $request): FleetMember
    {
        /** @var FleetMember */
        return $request->attributes->get('fleet_member');
    }
}
