<?php

declare(strict_types=1);

namespace App\Infrastructure\Dispatch;

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;
use App\Domain\Providers\H3Index;
use Foysal50x\H3\H3;
use Throwable;

/**
 * H3 through Uber's C library, bound by FFI.
 *
 * The vendor library speaks in 64-bit integers; this adapter is the only place
 * that form exists. Everything above it - services, models, the API, the two
 * portals - sees hex strings.
 */
final class FfiH3Index implements H3Index
{
    private ?H3 $h3 = null;

    private bool $attempted = false;

    private ?H3NotConfiguredException $failure = null;

    public function __construct(
        private readonly int $defaultResolution = 8,
        private readonly ?string $libraryPath = null,
    ) {}

    /**
     * Why H3 is unavailable, or null if it is fine.
     *
     * Used by the readiness check and the health endpoint so an operator is
     * told which of the three causes they have rather than being left to guess.
     */
    public function diagnose(): ?H3NotConfiguredException
    {
        try {
            $this->library();

            return null;
        } catch (H3NotConfiguredException $e) {
            return $e;
        }
    }

    public function latLngToCell(float $lat, float $lng, int $resolution): string
    {
        return $this->stringify(
            $this->library()->latLngToCell($lat, $lng, $resolution ?: $this->defaultResolution)
        );
    }

    public function cellToLatLng(string $cell): array
    {
        // The vendor returns ['lat' => float, 'lng' => float]; callers want a
        // positional pair they can destructure.
        $point = $this->library()->cellToLatLng($this->parse($cell));

        return [$point['lat'], $point['lng']];
    }

    public function gridDisk(string $cell, int $k): array
    {
        return array_map(
            fn (int $c): string => $this->stringify($c),
            $this->library()->gridDisk($this->parse($cell), $k)
        );
    }

    public function gridRing(string $cell, int $k): array
    {
        return array_map(
            fn (int $c): string => $this->stringify($c),
            $this->library()->gridRing($this->parse($cell), $k)
        );
    }

    public function gridDistance(string $from, string $to): int
    {
        return $this->library()->gridDistance($this->parse($from), $this->parse($to));
    }

    public function averageEdgeKm(int $resolution): float
    {
        // Published H3 averages. Only the resolutions plausible for urban
        // dispatch are listed; anything else is a configuration mistake and
        // should fail rather than silently estimate.
        return match ($resolution) {
            6 => 3.229,
            7 => 1.220,
            8 => 0.461,
            9 => 0.174,
            10 => 0.066,
            default => throw new \InvalidArgumentException(
                "No average edge length recorded for H3 resolution {$resolution}."
            ),
        };
    }

    public function isConfigured(): bool
    {
        try {
            $this->library();

            return true;
        } catch (H3NotConfiguredException) {
            return false;
        }
    }

    /**
     * Resolve the library once, and remember a failure so a missing FFI
     * extension does not cost a load attempt on every dispatch query.
     */
    private function library(): H3
    {
        if ($this->h3 !== null) {
            return $this->h3;
        }

        if ($this->attempted && $this->failure !== null) {
            throw $this->failure;
        }

        $this->attempted = true;

        if (! extension_loaded('FFI')) {
            throw $this->failure = H3NotConfiguredException::extensionMissing();
        }

        /*
         * ffi.enable="preload" permits FFI on the command line and blocks it
         * everywhere else, so this is checked before attempting the load -
         * otherwise the error surfaces as a generic library failure and sends
         * whoever is debugging it hunting for a missing .dylib that is
         * actually present.
         */
        $enable = strtolower((string) ini_get('ffi.enable'));

        if (! in_array($enable, ['1', 'true', 'on'], true) && PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            throw $this->failure = H3NotConfiguredException::ffiRestricted();
        }

        try {
            return $this->h3 = H3::getInstance($this->libraryPath);
        } catch (Throwable $e) {
            throw $this->failure = H3NotConfiguredException::libraryUnavailable($e->getMessage());
        }
    }

    private function stringify(int $cell): string
    {
        return strtolower($this->library()->h3ToString($cell));
    }

    private function parse(string $cell): int
    {
        return $this->library()->stringToH3($cell);
    }
}
