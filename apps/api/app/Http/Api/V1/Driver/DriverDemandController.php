<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Dispatch\DemandHeatmap;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The demand map for the driver's city (enterprise gaps B2): busy
 * neighbourhoods by where orders are collected, refreshed every few minutes.
 *
 * Takes no position from the phone. The same map goes to every driver of the
 * city; the app works out which busy areas are near the driver on the phone
 * itself, and only when the driver has allowed it to use their location.
 */
final class DriverDemandController extends Controller
{
    public function __construct(private readonly DemandHeatmap $heatmap) {}

    public function show(Request $request): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');

        return ApiResponse::data($this->heatmap->forCity((int) $driver->getAttribute('city_id')));
    }
}
