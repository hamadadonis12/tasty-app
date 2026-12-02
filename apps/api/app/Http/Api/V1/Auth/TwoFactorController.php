<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Auth;

use App\Application\Accounts\TwoFactor;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Turning two-factor sign-in on and off for one's own account.
 */
final class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    /** Step one: a secret to add to the authenticator app. */
    public function store(Request $request): JsonResponse
    {
        return ApiResponse::data($this->twoFactor->begin($request->user()), status: 201);
    }

    /** Step two: a code from the app proves it was added. */
    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:12']]);

        return ApiResponse::data([
            'enabled' => true,
            'recovery_codes' => $this->twoFactor->confirm($request->user(), $validated['code']),
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        $this->twoFactor->disable($request->user(), $validated['password'], $validated['code']);

        return ApiResponse::noContent();
    }
}
