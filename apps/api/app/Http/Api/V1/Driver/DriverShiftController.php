<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Drivers\DriverShifts;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        return ApiResponse::data($this->shifts->forDriver($driver));
    }
}
