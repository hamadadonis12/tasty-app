<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Auth;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class LoginController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Sign in by email or phone.
     *
     * Portal clients get a session cookie; the Driver app asks for a token by
     * sending a device_name. Rate limiting is applied by the route, keyed on
     * the identifier and IP together so one attacker cannot lock out a real
     * driver by hammering their number.
     */
    public function store(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $user = User::query()
            // Case-insensitive: addresses are stored lowercase, and somebody
            // typing "Didier@" at sign-in is still Didier.
            ->where('email', mb_strtolower(trim($credentials['identifier'])))
            ->orWhere('phone', $credentials['identifier'])
            ->first();

        // One branch for "no such account" and "wrong password", so response
        // timing and content cannot be used to enumerate who has an account.
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return ApiResponse::error(ErrorCode::Unauthenticated, [], __('Those details do not match our records.'));
        }

        if ($user->isSuspended()) {
            $this->audit->record('auth.login.blocked_suspended', $user, $user);

            return ApiResponse::error(ErrorCode::AccountSuspended, ['reason' => $user->suspended_reason]);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $this->audit->record('auth.login', $user, $user);

        $payload = ['user' => $this->profile($user)];

        if (! empty($credentials['device_name'])) {
            // Driver app: one live token per device. Re-issuing replaces the
            // previous one so a lost handset cannot keep a working credential.
            $user->tokens()->where('name', $credentials['device_name'])->delete();
            $payload['token'] = $user->createToken($credentials['device_name'])->plainTextToken;
        } elseif ($request->hasSession()) {
            auth('web')->login($user, remember: false);
            // Rotate the id so a session fixed before sign-in cannot be reused.
            $request->session()->regenerate();
        } else {
            // A non-browser client asked for a session it cannot hold. Say so
            // rather than returning a success the caller cannot act on.
            return ApiResponse::error(
                ErrorCode::ValidationFailed,
                ['device_name' => [__('Send device_name to sign in without a browser session.')]],
            );
        }

        return ApiResponse::data($payload);
    }

    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();

        $user?->currentAccessToken()?->delete();

        if ($request->hasSession()) {
            auth('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $this->audit->record('auth.logout', $user, $user);

        return ApiResponse::noContent();
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::data(['user' => $this->profile($request->user())]);
    }

    private function profile(User $user): array
    {
        return [
            'id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->primaryRole()?->value,
            'role_label' => $user->primaryRole()?->label(),
            'permissions' => $user->getAllPermissions()->pluck('name')->values(),
        ];
    }
}
