<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Ending the credential a request came in with, whatever kind it is
 * (audit G-170).
 *
 * A phone sends a token; a browser on the same domain may instead send a
 * session cookie, for which Sanctum reports a stand-in "token" that cannot be
 * deleted. Calling delete() on that crashed sign-out and suspension. A token
 * is deleted; a cookie session is ended.
 */
final class CurrentCredential
{
    public static function revoke(Request $request): void
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();

            return;
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
