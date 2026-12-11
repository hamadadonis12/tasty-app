<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Accounts\AdminNetwork;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin API only for people at an allowed network address, checked again
 * behind Caddy's own check (docs/ops/admin-vpn.md).
 *
 * The admin console calls the API from its server and passes on the
 * person's address (X-Forwarded-For, audit G-162), which Laravel believes
 * only from TRUSTED_PROXIES - the private network the console and Caddy run
 * on - so nobody on the internet can name their own address here. Caddy
 * itself never believes a client's X-Forwarded-For.
 *
 * Only the admin routes: the restaurant portal, the apps and the rest of the
 * API are not limited by address.
 */
final class RequireAllowedAdminNetwork
{
    public function __construct(private readonly AdminNetwork $network) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->network->allows($request->ip())) {
            return ApiResponse::error(ErrorCode::AdminNetworkNotAllowed);
        }

        return $next($request);
    }
}
