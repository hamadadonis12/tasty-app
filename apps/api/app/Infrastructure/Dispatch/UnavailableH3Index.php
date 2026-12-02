<?php

declare(strict_types=1);

namespace App\Infrastructure\Dispatch;

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;
use App\Domain\Providers\H3Index;

/**
 * Bound when no H3 library can be reached.
 *
 * Every method throws. That is the design, not an oversight: dispatch that
 * cannot index hexagonally must stop and say so, because the only available
 * approximation - a circular radius - would produce driver choices the admin
 * portal would then describe, wrongly, as H3 dispatch.
 */
final class UnavailableH3Index implements H3Index
{
    public function latLngToCell(float $lat, float $lng, int $resolution): string
    {
        throw H3NotConfiguredException::make();
    }

    public function cellToLatLng(string $cell): array
    {
        throw H3NotConfiguredException::make();
    }

    public function gridDisk(string $cell, int $k): array
    {
        throw H3NotConfiguredException::make();
    }

    public function gridRing(string $cell, int $k): array
    {
        throw H3NotConfiguredException::make();
    }

    public function gridDistance(string $from, string $to): int
    {
        throw H3NotConfiguredException::make();
    }

    public function averageEdgeKm(int $resolution): float
    {
        throw H3NotConfiguredException::make();
    }

    public function isConfigured(): bool
    {
        return false;
    }
}
