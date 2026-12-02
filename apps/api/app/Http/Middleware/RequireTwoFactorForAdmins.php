<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin console only for administrators who have turned on two-factor.
 *
 * An administrator without it can still sign in and reach the two-factor
 * setup endpoints - which sit outside the admin routes - and nothing else in
 * the console, so the only thing they can do is turn it on. Controlled by
 * TWO_FACTOR_REQUIRED_FOR_ADMINS; on by default everywhere but local and
 * testing.
 */
final class RequireTwoFactorForAdmins
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (config('auth.two_factor.required_for_admins')
            && $user?->hasRole(Role::TastyLifeAdmin->value)
            && ! $user->hasTwoFactor()) {
            return ApiResponse::error(ErrorCode::TwoFactorRequired);
        }

        return $next($request);
    }
}
