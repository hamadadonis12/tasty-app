<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Api\V1\Support\CurrentCredential;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects suspended accounts on every authenticated request.
 *
 * Checking only at login would let a suspended driver keep working until their
 * token expired. This runs on each request, and revokes the credential it was
 * presented with so the next one fails at the guard.
 */
final class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isSuspended()) {
            CurrentCredential::revoke($request);

            return ApiResponse::error(ErrorCode::AccountSuspended, [
                'reason' => $user->suspended_reason,
            ]);
        }

        return $next($request);
    }
}
