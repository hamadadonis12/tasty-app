<?php

declare(strict_types=1);

namespace App\Domain\Providers;

/**
 * Travel-time estimation between two H3 cells.
 *
 * The seam exists so a real road-routing provider can replace the demo
 * estimator without touching dispatch. Every estimate carries the name of the
 * estimator that produced it, so no surface can present a grid approximation
 * as though a routing engine had driven the streets.
 */
interface RouteEstimator
{
    /**
     * @return array{minutes: float, km: float, estimator: string, simulated: bool}
     */
    public function estimate(string $fromCell, string $toCell, ?string $vehicleType = null): array;

    public function isConfigured(): bool;

    public function name(): string;
}
