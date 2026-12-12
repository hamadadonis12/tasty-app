<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Partners\PartnerKeys;
use App\Application\Partners\PartnerScopes;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Models\PartnerApp;
use App\Models\PosConnection;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The POS API's key and location check (docs/integrations/pos-api.md,
 * "Authentication").
 *
 * The key comes as `Authorization: Bearer tlp_...` or `X-Api-Key: tlp_...`
 * and must belong to a partner app with the pos:integrate scope. The
 * location in the path must be connected to that app, and a key made for one
 * location works for that location only. A location that is not the key's
 * answers 404, exactly like one that does not exist. A connection not yet
 * switched on (or switched off) may be read, not changed: 403 with
 * `details.reason = connection_not_active`.
 */
final class AuthenticatePos
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) ($request->bearerToken() ?? $request->header('X-Api-Key', ''));
        $key = $token === '' ? null : app(PartnerKeys::class)->authenticate($token);

        if ($key === null) {
            return ApiResponse::error(ErrorCode::Unauthenticated);
        }

        $app = $key->getRelationValue('app');

        if (! $app instanceof PartnerApp || ! in_array(PartnerScopes::POS, (array) $app->scopes, true)) {
            return ApiResponse::error(ErrorCode::Forbidden, ['reason' => 'not_a_pos_provider']);
        }

        $location = (string) $request->route('location');
        $connection = PosConnection::query()->where('public_id', $location)->whereNull('removed_at')->first();
        $keyLocation = $key->getAttribute('pos_connection_id');

        if ($connection === null || $connection->partner_app_id !== $app->id
            || ($keyLocation !== null && (int) $keyLocation !== $connection->id)) {
            return ApiResponse::error(ErrorCode::NotFound);
        }

        if (! $connection->isActive() && ! $request->isMethodSafe()) {
            return ApiResponse::error(ErrorCode::Forbidden, ['reason' => 'connection_not_active'],
                __('This location is not switched on in TastyLife. The restaurant switches it on in its portal, under Integrations.'));
        }

        $request->attributes->set('partner_key', $key);
        $request->attributes->set('partner_app', $app);
        $request->attributes->set('pos_connection', $connection);

        return $next($request);
    }
}
