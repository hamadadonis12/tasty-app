<?php

declare(strict_types=1);

namespace App\Support\Resilience;

use RuntimeException;

/**
 * The service is not being called right now: it failed too often just before.
 * A queued job that gets this retries later; a request carries on without it
 * where it can.
 */
final class CircuitOpenException extends RuntimeException
{
    public function __construct(public readonly string $service, public readonly int $retryAfterSeconds)
    {
        parent::__construct("{$service} is not being called for {$retryAfterSeconds} s: it failed repeatedly.");
    }
}
