<?php

declare(strict_types=1);

namespace App\Support\Resilience;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * The service itself is failing (a server error, or it asked us to slow down),
 * as opposed to refusing this one request. Only this, and a connection that
 * could not be made, count towards opening a circuit breaker.
 */
final class ServiceUnavailable extends RuntimeException
{
    public static function isOutage(Response $response): bool
    {
        return $response->serverError() || $response->status() === 429;
    }
}
