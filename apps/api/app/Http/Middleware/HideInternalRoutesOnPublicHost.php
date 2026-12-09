<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin API and the metrics answer "not found" on the public API host.
 *
 * On a single server Caddy already refuses /api/v1/admin/* and
 * /api/v1/system/metrics from the internet (deploy/Caddyfile). On Kubernetes
 * there is no Caddy: the ingress sends every path to the API. The admin
 * console and Prometheus reach the API inside the cluster by its service
 * name, never by the public host, so a request that names the public host
 * for these paths came from outside and gets the same 404 as Caddy gives.
 *
 * PUBLIC_API_HOST names that host (the Helm chart sets it from hosts.api).
 * Empty turns this off.
 */
final class HideInternalRoutesOnPublicHost
{
    private const INTERNAL = ['api/v1/admin', 'api/v1/admin/*', 'api/v1/system/metrics'];

    public function handle(Request $request, Closure $next): Response
    {
        $public = self::normalise((string) config('app.public_api_host'));

        if ($public !== '' && $request->is(...self::INTERNAL) && $this->namesPublicHost($request, $public)) {
            return ApiResponse::error(ErrorCode::NotFound);
        }

        return $next($request);
    }

    /**
     * Fail closed (PR #53 review, finding 5): the paths are refused when the
     * Host header names the public host, or when the host the request
     * resolves to does (X-Forwarded-Host from a trusted proxy), each written
     * one way - "API.Example.com.:443" is api.example.com. A forwarded host
     * can therefore never open them for a request that reached the public
     * host, nor a trailing dot slip past.
     */
    private function namesPublicHost(Request $request, string $public): bool
    {
        return self::normalise((string) $request->headers->get('host')) === $public
            || self::normalise($request->getHost()) === $public;
    }

    /** Lower case, no port, no trailing dot. */
    private static function normalise(string $host): string
    {
        $host = mb_strtolower(trim($host));

        if (str_starts_with($host, '[')) {
            // An IPv6 literal, possibly with a port: [::1]:8080.
            $end = strpos($host, ']');

            return $end === false ? $host : substr($host, 0, $end + 1);
        }

        return rtrim((string) preg_replace('/:\d*$/', '', $host), '.');
    }
}
