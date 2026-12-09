<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Partners\PartnerKeys;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The partner API's key check (tracker G-126).
 *
 * The key comes as `Authorization: Bearer tlp_...` or `X-Api-Key: tlp_...`.
 * A missing, wrong, revoked or expired key is 401; a key whose app lacks the
 * route's scope is 403. The key is put on the request for the controllers,
 * which only ever read the app's own restaurants.
 */
final class AuthenticatePartner
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $token = (string) ($request->bearerToken() ?? $request->header('X-Api-Key', ''));
        $key = $token === '' ? null : app(PartnerKeys::class)->authenticate($token);

        if ($key === null) {
            return ApiResponse::error(ErrorCode::Unauthenticated);
        }

        $app = $key->getRelationValue('app');

        if ($scope !== null && ($app === null || ! PartnerKeys::allows($app, $scope))) {
            return ApiResponse::error(ErrorCode::Forbidden);
        }

        $request->attributes->set('partner_key', $key);
        $request->attributes->set('partner_app', $app);

        return $next($request);
    }
}
