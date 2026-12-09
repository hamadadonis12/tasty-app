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
        $public = mb_strtolower(trim((string) config('app.public_api_host')));

        if ($public !== '' && mb_strtolower($request->getHost()) === $public && $request->is(...self::INTERNAL)) {
            return ApiResponse::error(ErrorCode::NotFound);
        }

        return $next($request);
    }
}
