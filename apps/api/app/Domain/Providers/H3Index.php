<?php

declare(strict_types=1);

namespace App\Domain\Providers;

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;

/**
 * Hexagonal geospatial indexing.
 *
 * Cells cross this boundary as lowercase hex strings, never as integers. H3
 * indexes occupy the full 64-bit range while PHP integers are signed, so an
 * integer that survives one round trip can still be corrupted by a database
 * driver or a JSON encoder along the way. The string form is what the schema
 * stores (char(15)) and what the API returns.
 *
 * Implementations that cannot reach a real H3 library must throw
 * {@see H3NotConfiguredException} from every method rather than approximate.
 * Circular-radius matching is not a substitute for hexagonal indexing, and a
 * radius search presented as H3 would misrepresent how dispatch actually
 * chose a driver.
 */
interface H3Index
{
    /** Cell containing the coordinate, as a 15-character hex string. */
    public function latLngToCell(float $lat, float $lng, int $resolution): string;

    /** Centre of the cell, as [lat, lng]. Not the point it was derived from. */
    public function cellToLatLng(string $cell): array;

    /** Every cell within $k rings of $cell, including $cell itself. */
    public function gridDisk(string $cell, int $k): array;

    /** Only the cells at exactly $k rings from $cell. */
    public function gridRing(string $cell, int $k): array;

    /** Ring count between two cells. */
    public function gridDistance(string $from, string $to): int;

    /** Average edge length in kilometres at a resolution, for distance estimates. */
    public function averageEdgeKm(int $resolution): float;

    public function isConfigured(): bool;
}
