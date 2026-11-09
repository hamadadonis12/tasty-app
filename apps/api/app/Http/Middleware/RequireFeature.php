<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Features\FeatureFlags;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A route that exists only while its feature is on for the caller.
 *
 * Answers 404, as if the route were absent, rather than 403: a switched-off
 * feature is not something the caller lacks permission for.
 */
final class RequireFeature
{
    public function __construct(private readonly FeatureFlags $flags) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! $this->flags->active($feature, $request->user())) {
            return ApiResponse::error(ErrorCode::NotFound);
        }

        return $next($request);
    }
}
