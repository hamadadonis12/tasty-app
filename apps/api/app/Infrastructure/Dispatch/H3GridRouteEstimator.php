<?php

declare(strict_types=1);

namespace App\Infrastructure\Dispatch;

use App\Domain\Drivers\VehicleType;
use App\Domain\Providers\H3Index;
use App\Domain\Providers\RouteEstimator;

/**
 * Demo estimator: H3 grid distance scaled by a detour factor and a vehicle speed.
 *
 * Straight-line hex distance is not road distance, so a detour factor stands
 * in for the fact that Kinshasa's usable routes are a sparse arterial network
 * rather than a grid. The result is honest about itself - simulated is always
 * true and the estimator is named "h3-grid" - so nothing downstream can dress
 * it up as real routing.
 */
final class H3GridRouteEstimator implements RouteEstimator
{
    public function __construct(private readonly H3Index $h3) {}

    public function estimate(string $fromCell, string $toCell, ?string $vehicleType = null): array
    {
        $resolution = (int) config('dispatch.h3.resolution');
        $rings = $this->h3->gridDistance($fromCell, $toCell);

        $detour = (float) config('dispatch.route_estimator.detour_factor');
        $km = $rings * $this->h3->averageEdgeKm($resolution) * 2 * $detour;

        $speed = $vehicleType !== null && ($vehicle = VehicleType::tryFrom($vehicleType)) !== null
            ? $vehicle->averageSpeedKmh()
            : (float) config('dispatch.route_estimator.speed_kmh');

        return [
            'minutes' => $speed > 0 ? round(($km / $speed) * 60, 1) : 0.0,
            'km' => round($km, 2),
            'estimator' => 'h3-grid',
            // Never false. This is an approximation, and every surface that
            // shows an ETA from it must be able to say so.
            'simulated' => true,
        ];
    }

    public function isConfigured(): bool
    {
        return $this->h3->isConfigured();
    }

    public function name(): string
    {
        return 'h3-grid';
    }
}
