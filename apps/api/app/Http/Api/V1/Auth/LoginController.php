<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Auth;

use App\Application\Accounts\AdminRoles;
use App\Application\Accounts\SignInSessions;
use App\Application\Accounts\TwoFactor;
use App\Application\Accounts\TwoFactorPolicy;
use App\Application\Audit\AuditLogger;
use App\Application\Cities\AdminCityScope;
use App\Application\Devices\DeviceRegistry;
use App\Domain\Accounts\LoginIdentifier;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Api\V1\Support\CurrentCredential;
use App\Http\Controllers\Controller;
use App\Models\AdministratorRole;
use App\Models\Driver;
use App\Models\User;
use App\Support\Security\KnownSignIns;
use App\Support\Security\LoginLimits;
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
     * Every client gets a bearer token named by its device_name: the driver
     * app per phone, the portals per browser sign-in. There is no cookie
     * session any more (review M2): no first-party client used it, and a
     * session lived on in Redis after "sign out everywhere" deleted the
     * account's tokens. Rate limiting is applied by the route.
     */
    public function store(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
            // The driver app's phone: install id, system, push token (optional).
            ...DeviceRegistry::rules(),
        ]);

        /*
         * A phone typed the way people write it - "089 123 4567" - is the
         * same number as +243891234567 (audit DA-15). Only the stored E.164
         * form used to match. The rate limits use the same rule (audit M1).
         */
        $identifier = LoginIdentifier::normalise($credentials['identifier']);
        $phone = LoginIdentifier::phone($credentials['identifier']);

        $user = User::query()
            // Case-insensitive: addresses are stored lowercase, and somebody
            // typing "Didier@" at sign-in is still Didier.
            ->where('email', $identifier)
            ->when($phone !== null, fn ($q) => $q->orWhere(fn ($n) => $n->wherePhone($phone)))
            ->first();

        /*
         * The per-account limits (LoginLimits), claimed before the password
         * is checked. A device or address this account signed in from before
         * is held to less of them, so strangers spending them never keep the
         * person out. Keyed the same way whether or not the account exists,
         * so neither says who has one.
         */
        $subject = $user !== null ? 'user:'.$user->id : 'login:'.$identifier;
        $wait = LoginLimits::claim($subject, $request->ip(), KnownSignIns::deviceOf($request));

        if ($wait > 0) {
            return ApiResponse::error(ErrorCode::RateLimited, ['retry_after_seconds' => $wait], __('Too many attempts. Please wait and try again.'))
                ->header('Retry-After', (string) $wait);
        }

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

        /*
         * A hash made with an older algorithm or cost (bcrypt before the move
         * to Argon2id) is replaced now, while the password is at hand. The
         * "hashed" cast hashes the plain value with the current settings.
         */
        if (Hash::needsRehash((string) $user->getAuthPassword())) {
            $user->forceFill(['password' => $credentials['password']])->save();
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
                'challenge' => $this->twoFactor->challenge($user, (string) $credentials['device_name']),
            ]);
        }

        return $this->issue($request, $user, (string) $credentials['device_name']);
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

        // A challenge started before device_name was required carries none.
        return $this->issue($request, $user, $device === '' ? 'portal' : $device);
    }

    private function issue(Request $request, User $user, string $deviceName): JsonResponse
    {
        $user->forceFill(['last_login_at' => now()])->save();
        $this->audit->record('auth.login', $user, $user);
        KnownSignIns::remember('user:'.$user->id, $request->ip(), KnownSignIns::deviceOf($request));

        $payload = ['user' => $this->profile($user)];

        // Driver app: one live token per device. Re-issuing replaces the
        // previous one so a lost handset cannot keep a working credential.
        $user->tokens()->where('name', $deviceName)->delete();
        $payload['token'] = $user->createToken($deviceName, ['*'], self::expiryFor($user, $deviceName))->plainTextToken;

        /*
         * The portals name each browser sign-in separately, so a second
         * browser no longer signs the first one out (audits OP-03,
         * AP-04). The newest few stay live; older ones are retired so
         * sign-ins cannot pile up working credentials.
         */
        $keep = $user->tokens()->orderByDesc('id')->limit(self::LIVE_TOKENS_PER_ACCOUNT)->pluck('id');
        $user->tokens()->whereNotIn('id', $keep)->delete();

        // Only the driver app's phone is recorded. The portals send a device
        // too, a browser ("web"), only so a sign-in there is recognised.
        if ($request->has('device') && $request->input('device.platform') !== 'web'
            && Driver::where('user_id', $user->id)->exists()) {
            app(DeviceRegistry::class)->recordFromRequest($request, $user, 'driver');
            // The signed-in devices list, and a notice for a new phone (B4).
            app(SignInSessions::class)->signedIn($user, 'driver', $payload['token'], $request);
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
            /**
             * An administrator's roles, by name (tracker B1). Empty for everyone else.
             *
             * @var list<string>
             */
            'admin_roles' => $user->isAdmin()
                ? array_map(fn (AdministratorRole $r): string => $r->displayName(), app(AdminRoles::class)->rolesOf($user))
                : [],
            /**
             * The cities an administrator is limited to; empty for every city.
             *
             * @var list<array{id: string, name: string}>
             */
            'admin_cities' => $user->isAdmin() ? (app(AdminCityScope::class)->citiesOf([(int) $user->id])[(int) $user->id] ?? []) : [],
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
     *
     * Decided by the account's role first, not only by the name the client
     * sends (review L1): an administrator who sent device_name "x" got a
     * 30-day token. Administrators always get 4 hours, restaurant owners,
     * staff and fleet managers 12, whatever the device is called.
     */
    private static function expiryFor(User $user, string $deviceName): ?\DateTimeInterface
    {
        return match (true) {
            $user->isAdmin(), str_starts_with($deviceName, 'admin-console') => now()->addHours(4),
            $user->hasAnyRole([Role::RestaurantOwner->value, Role::RestaurantStaff->value, Role::FleetManager->value]),
            str_starts_with($deviceName, 'owner-portal'), str_starts_with($deviceName, 'fleet-portal') => now()->addHours(12),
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
