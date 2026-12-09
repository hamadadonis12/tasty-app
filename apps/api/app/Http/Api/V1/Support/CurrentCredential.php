<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Support;

use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Ending the credential a request came in with (audit G-170).
 *
 * Every client sends a token. The API no longer starts cookie sessions
 * (review M2), but a stand-in "token" that cannot be deleted can still reach
 * here (Sanctum's TransientToken); calling delete() on it crashed sign-out
 * and suspension, so only a real token is deleted.
 */
final class CurrentCredential
{
    public static function revoke(Request $request): void
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }
}
