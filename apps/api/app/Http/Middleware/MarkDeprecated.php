<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Announces that a route is going away, in the response itself.
 *
 *   ->middleware('deprecated:2026-11-10,2027-05-10')   deprecated on, removed on
 *
 * Sends Deprecation (RFC 9745) and Sunset (RFC 8594) headers and a Link to
 * the policy, so a client can log a warning long before anything breaks. See
 * docs/api/versioning.md for the notice periods.
 */
final class MarkDeprecated
{
    public function handle(Request $request, Closure $next, string $deprecatedOn, string $sunsetOn): Response
    {
        $response = $next($request);

        $response->headers->set('Deprecation', '@'.Carbon::parse($deprecatedOn, 'UTC')->getTimestamp());
        $response->headers->set('Sunset', Carbon::parse($sunsetOn, 'UTC')->toRfc7231String());
        $response->headers->set('Link', '<'.config('app.url').'/docs/api/versioning>; rel="deprecation"', false);

        return $response;
    }
}
