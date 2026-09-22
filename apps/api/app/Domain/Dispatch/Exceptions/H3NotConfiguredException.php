<?php

declare(strict_types=1);

namespace App\Domain\Dispatch\Exceptions;

use RuntimeException;

/**
 * The H3 library is unreachable, so dispatch cannot run.
 *
 * Surfaces as DISPATCH_H3_UNAVAILABLE (503). Deliberately fatal: the
 * alternative would be to fall back to matching drivers within a circular
 * radius and keep calling it hexagonal dispatch, which would make the admin
 * portal's dispatch explanations untrue.
 */
final class H3NotConfiguredException extends RuntimeException
{
    public static function make(): self
    {
        return new self(
            'The H3 geospatial library is not available. Dispatch requires it; '
            .'install the H3 C library and enable the PHP FFI extension.'
        );
    }
}
