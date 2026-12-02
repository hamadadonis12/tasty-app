<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticate the caller if they sent a token, without requiring one.
 *
 * Some endpoints are open to guests and *better* for a signed-in customer.
 * Cart pricing is the example: a guest prices against a coordinate, while a
 * customer who has signed in prices against one of their saved addresses -
 * and that address can only be looked up if we know who they are.
 *
 * Without this, a public route never resolves a guard at all, so
 * `$request->user()` is null even when a perfectly good bearer token is
 * attached. The endpoint then refuses the signed-in customer for being
 * unauthenticated, which is the opposite of what happened.
 *
 * Deliberately not `auth:sanctum`: that would turn a guest away from a screen
 * they are supposed to reach without an account. A bad token is treated the
 * same as no token - the request continues as a guest rather than failing,
 * because the endpoint works either way.
 */
final class ResolvesOptionalCustomer
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null && $request->bearerToken() !== null) {
            $user = $request->user('sanctum');

            // A suspended account is treated as a guest here (audit G-169):
            // this route is open to guests anyway, but must not act as them.
            if ($user !== null && ! $user->isSuspended()) {
                // Bound for the rest of the request, so controllers and
                // policies see the same caller the token names.
                $request->setUserResolver(fn () => $user);
            }
        }

        return $next($request);
    }
}
