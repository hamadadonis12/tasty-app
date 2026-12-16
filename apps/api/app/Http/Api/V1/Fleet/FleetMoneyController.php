<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Reporting\FleetMoney;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The fleet's payouts and the cash it and its drivers hold (owner only). */
final class FleetMoneyController extends Controller
{
    public function __invoke(Request $request, FleetMoney $money): JsonResponse
    {
        return ApiResponse::data($money->summary((int) $request->attributes->get('fleet_id'), (int) $request->attributes->get('fleet_city_id')));
    }
}
