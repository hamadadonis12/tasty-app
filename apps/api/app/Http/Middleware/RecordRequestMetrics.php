<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Monitoring\RequestMetrics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Counts every API request after the response is ready. */
final class RecordRequestMetrics
{
    public function __construct(private readonly RequestMetrics $metrics) {}

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);

        $response = $next($request);

        $this->metrics->record($response->getStatusCode(), (hrtime(true) - $started) / 1e6);

        return $response;
    }
}
