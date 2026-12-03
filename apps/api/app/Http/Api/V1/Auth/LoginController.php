<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Auth;

use App\Application\Accounts\TwoFactor;
use App\Application\Accounts\TwoFactorPolicy;
use App\Application\Audit\AuditLogger;
use App\Application\Devices\DeviceRegistry;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Api\V1\Support\CurrentCredential;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class LoginController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TwoFactor $twoFactor,
    ) {}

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
            // The driver app's phone: install id, system, push token (optional).
            ...DeviceRegistry::rules(),
        ]);

        /*
         * A phone typed the way people write it - "089 123 4567" - is the
         * same number as +243891234567 (audit DA-15). Only the stored E.164
         * form used to match.
         */
        $phone = $credentials['identifier'];
        if (! str_contains($phone, '@')) {
            try {
                $phone = PhoneNumber::parse($phone)->e164;
            } catch (\Throwable) {
                // Not a phone number either; matches nothing below.
            }
        }

        $user = User::query()
            // Case-insensitive: addresses are stored lowercase, and somebody
            // typing "Didier@" at sign-in is still Didier.
            ->where('email', mb_strtolower(trim($credentials['identifier'])))
            ->orWhere('phone', $phone)
            ->first();

        // One branch for "no such account" and "wrong password", so response
        // timing and content cannot be used to enumerate who has an account.
        // An unknown account still pays for one hash check: skipping it made
        // "no such account" answer measurably faster (audit G-144).
        $matches = Hash::check($credentials['password'], $user === null ? self::dummyHash() : (string) $user->getAuthPassword());

        if (! $user || ! $matches) {
            if ($user) {
                // Never the password itself. Lets an operator see guessing.
                $this->audit->record('auth.login.failed', $user, $user);
            }

            return ApiResponse::error(ErrorCode::Unauthenticated, [], __('Those details do not match our records.'));
        }

        if ($user->isSuspended()) {
            $this->audit->record('auth.login.blocked_suspended', $user, $user);

            return ApiResponse::error(ErrorCode::AccountSuspended, ['reason' => $user->suspended_reason]);
        }

        /*
         * Two-factor: the password alone earns a challenge, not a session.
         * The credentials are issued by answerTwoFactor() once a code from
         * the authenticator app, or a recovery code, comes back.
         */
        if ($user->hasTwoFactor()) {
            $this->audit->record('auth.login.two_factor_challenged', $user, $user);

            return ApiResponse::data([
                'two_factor_required' => true,
                'challenge' => $this->twoFactor->challenge($user, (string) ($credentials['device_name'] ?? '')),
            ]);
        }

        return $this->issue($request, $user, $credentials['device_name'] ?? null);
    }

    /**
     * The second step of a two-factor sign-in.
     */
    public function answerTwoFactor(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge' => ['required', 'string', 'max:64'],
            'code' => ['required', 'string', 'max:32'],
            ...DeviceRegistry::rules(),
        ]);

        ['user' => $user, 'device' => $device] = $this->twoFactor->answer($validated['challenge'], $validated['code']);

        return $this->issue($request, $user, $device === '' ? null : $device);
    }

    private function issue(Request $request, User $user, ?string $deviceName): JsonResponse
    {
        $user->forceFill(['last_login_at' => now()])->save();
        $this->audit->record('auth.login', $user, $user);

        $payload = ['user' => $this->profile($user)];

        if (! empty($deviceName)) {
            // Driver app: one live token per device. Re-issuing replaces the
            // previous one so a lost handset cannot keep a working credential.
            $user->tokens()->where('name', $deviceName)->delete();
            $payload['token'] = $user->createToken($deviceName, ['*'], self::expiryFor($deviceName))->plainTextToken;

            /*
             * The portals name each browser sign-in separately, so a second
             * browser no longer signs the first one out (audits OP-03,
             * AP-04). The newest few stay live; older ones are retired so
             * sign-ins cannot pile up working credentials.
             */
            $keep = $user->tokens()->orderByDesc('id')->limit(self::LIVE_TOKENS_PER_ACCOUNT)->pluck('id');
            $user->tokens()->whereNotIn('id', $keep)->delete();

            // Only the driver app sends its phone; staff sign-ins have none.
            if ($request->has('device') && Driver::where('user_id', $user->id)->exists()) {
                app(DeviceRegistry::class)->recordFromRequest($request, $user, 'driver');
            }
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

        CurrentCredential::revoke($request);

        /*
         * A driver who signs out is not available for work (audit NF-110).
         * They used to stay "online" on the server, so dispatch kept
         * offering them orders nobody would see. Only when this was their
         * last live session - a second phone may still be working.
         */
        if ($user !== null && $user->tokens()->count() === 0) {
            Driver::where('user_id', $user->id)
                ->where('availability', 'online')
                ->update(['availability' => 'offline', 'idle_since' => null]);
        }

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
        $policy = app(TwoFactorPolicy::class);

        return [
            'id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->primaryRole()?->value,
            'role_label' => $user->primaryRole()?->label(),
            'permissions' => $user->getAllPermissions()->pluck('name')->values(),
            'two_factor_enabled' => $user->hasTwoFactor(),
            // True when this account may not use the admin console until it
            // turns two-factor on, so the console can send them to set it up.
            // False during a grace period (audit G-69).
            'two_factor_required' => $policy->appliesTo($user) && $policy->graceEndsAt($user) === null,
            // While a grace period lasts: when it ends, for the console's
            // reminder. Null otherwise.
            'two_factor_grace_ends_at' => $policy->graceEndsAt($user)?->toIso8601String(),
        ];
    }

    private const LIVE_TOKENS_PER_ACCOUNT = 10;

    /**
     * Portal tokens last as long as the portal's cookie (audits AP-14, OP-09).
     *
     * They used to live 30 days while the browser forgot them after 4 or 12
     * hours, so a copied cookie kept working for weeks. Apps keep the
     * long-lived default.
     */
    private static function expiryFor(string $deviceName): ?\DateTimeInterface
    {
        return match (true) {
            str_starts_with($deviceName, 'admin-console') => now()->addHours(4),
            str_starts_with($deviceName, 'owner-portal') => now()->addHours(12),
            default => null,
        };
    }

    /** A real hash of a random value, made once per process. */
    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(bin2hex(random_bytes(16)));
    }
}
