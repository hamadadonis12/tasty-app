<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Drivers\Fleets;
use App\Application\Reporting\FleetDriverReport;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The fleet's drivers: the list and one driver's page (docs/fleet/README.md). */
final class FleetDriverController extends Controller
{
    public function __construct(private readonly FleetDriverReport $report) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::data($this->report->list((int) $request->attributes->get('fleet_id')));
    }

    public function show(Request $request, string $driver): JsonResponse
    {
        $model = app(Fleets::class)->driverOf((int) $request->attributes->get('fleet_id'), $driver);

        return ApiResponse::data($this->report->profile($model));
    }
}
