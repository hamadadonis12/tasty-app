<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin API and the metrics answer "not found" unless the request was
 * made by a name only the private network uses.
 *
 * On a single server Caddy already refuses /api/v1/admin/* and
 * /api/v1/system/metrics from the internet (deploy/Caddyfile). On Kubernetes
 * there is no Caddy: the ingress sends every path to the API. The admin
 * console and Prometheus reach the API inside the network by its service
 * name ("web", "prod-tastylife-api", "...svc.cluster.local") or a pod's
 * private address, never by a public name.
 *
 * An allow-list (PR #60 review, tracker NF-163). This used to refuse only the
 * public host by name, so a request naming anything else got through: another
 * of the deployment's public names, a public address, or - depending on the
 * edge - an absolute-form request line whose Host header said something else.
 * Now the Host header, the host the request resolves to and any
 * X-Forwarded-Host must all be internal names: a name without a dot, a
 * cluster-local name, or a loopback or private address. Nothing new to
 * configure: the internal names are the ones the deployment already uses, so
 * the admin console keeps working whatever the settings say.
 *
 * PUBLIC_API_HOST turns it on (the Helm chart sets it from hosts.api, the
 * single-server compose file from API_HOST). Empty turns it off, as for local
 * development, where the API is reached as e.g. "tastylife.test".
 */
final class HideInternalRoutesOnPublicHost
{
    private const INTERNAL = [
        'api/v1/admin', 'api/v1/admin/*', 'api/v1/system/metrics',
        // The admin console's address check, asked by Caddy (docs/ops/admin-vpn.md).
        'api/v1/admin-gate', 'api/v1/admin-gate/*',
    ];

    /** Names that only resolve inside a cluster or a machine. */
    private const INTERNAL_SUFFIXES = ['.svc', '.svc.cluster.local', '.cluster.local', '.internal', '.localhost'];

    public function handle(Request $request, Closure $next): Response
    {
        $on = self::normalise((string) config('app.public_api_host')) !== '';

        if ($on && $request->is(...self::INTERNAL) && ! $this->madeInside($request)) {
            return ApiResponse::error(ErrorCode::NotFound);
        }

        return $next($request);
    }

    /**
     * Fail closed (PR #53 review, finding 5): every name the request carries
     * must be internal - the Host header, the host it resolves to (from a
     * trusted proxy's X-Forwarded-Host) and an X-Forwarded-Host from anyone,
     * which an edge proxy sets to the name it routed by - each written one
     * way, so "API.Example.com.:443" is api.example.com.
     */
    private function madeInside(Request $request): bool
    {
        $names = [(string) $request->headers->get('host'), $request->getHost()];

        foreach ($request->headers->all('x-forwarded-host') as $value) {
            array_push($names, ...explode(',', (string) $value));
        }

        foreach ($names as $name) {
            if (! self::isInternal(self::normalise($name))) {
                return false;
            }
        }

        return true;
    }

    private static function isInternal(string $host): bool
    {
        if ($host === '') {
            return false;
        }

        $ip = trim($host, '[]');

        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            // Loopback, private, link-local, carrier-grade NAT (pod networks)...
            // anything but an address the internet can reach.
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false;
        }

        if (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host) !== 1) {
            return false;
        }

        if (! str_contains($host, '.')) {
            return true;
        }

        foreach (self::INTERNAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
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
