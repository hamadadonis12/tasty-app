<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Auth;

use App\Application\Accounts\PasswordSetup;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Jobs\SendPasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Forgot password, and setting a password from an emailed link.
 *
 * Both public, both rate limited. The first answers identically whether or
 * not the address has an account, so it cannot be used to discover who works
 * where.
 */
final class PasswordController extends Controller
{
    public function __construct(private readonly PasswordSetup $passwords) {}

    public function forgot(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
        ]);

        // In the background, so the answer takes the same time whether or not
        // the address has an account.
        SendPasswordReset::dispatch($validated['email']);

        return ApiResponse::data([
            'message' => __('If that address has a TastyLife account, a reset link is on its way.'),
        ], status: 202);
    }

    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $this->passwords->complete($validated['email'], $validated['token'], $validated['password']);

        return ApiResponse::data([
            'message' => __('Your password is set. Sign in with it now.'),
        ]);
    }
}
