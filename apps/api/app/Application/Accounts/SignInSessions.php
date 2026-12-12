<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Application\Audit\AuditLogger;
use App\Events\PushRequested;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The phones an account is signed in on (enterprise gaps B4).
 *
 * - Each app sign-in is tagged with the phone it came from (its install id
 *   and system), so the customer can see "Signed-in devices" and sign the
 *   others out.
 * - The first sign-in from a phone the account has never used, when it has
 *   used another before, is told to the account holder: a push and a message
 *   in their inbox, with the phone's name and the time. Someone who got into
 *   the account learns nothing from it; the real owner learns at once.
 */
final class SignInSessions
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * After a sign-in from the customer or driver app. Never fails the
     * sign-in: a problem here is reported and the sign-in goes on.
     */
    public function signedIn(User $user, string $app, string $plainToken, Request $request): void
    {
        try {
            DB::transaction(fn () => $this->record($user, $app, $plainToken, $request));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function record(User $user, string $app, string $plainToken, Request $request): void
    {
        $install = $request->input('device.install_id');
        $platform = $request->input('device.platform');
        $model = $request->input('device.model');
        $model = is_string($model) && trim($model) !== '' ? mb_substr(trim($model), 0, 80) : null;

        if (! is_string($install) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $install) !== 1) {
            return;
        }

        $tokenId = (int) explode('|', $plainToken, 2)[0];
        PersonalAccessToken::query()->whereKey($tokenId)->where('tokenable_id', $user->id)->update([
            'install_id' => $install,
            'platform' => is_string($platform) && in_array($platform, ['ios', 'android', 'huawei'], true) ? $platform : null,
            'device_model' => $model,
        ]);

        $known = DB::table('known_sign_in_devices')->where('user_id', $user->id)->where('app', $app);
        $seenBefore = (clone $known)->where('install_id', $install)->exists();
        $hasOthers = (clone $known)->where('install_id', '!=', $install)->exists();

        DB::table('known_sign_in_devices')->upsert([[
            'user_id' => $user->id,
            'app' => $app,
            'install_id' => $install,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]], ['user_id', 'app', 'install_id'], ['last_seen_at']);

        if ($seenBefore || ! $hasOthers) {
            return;
        }

        $device = $model ?? self::platformName(is_string($platform) ? $platform : null);

        event(new PushRequested(
            (int) $user->id,
            $app,
            [self::translatable('New sign-in to your account'), self::translatable('Your TastyLife account was signed in on :device. If this was not you, open Signed-in devices in your account and sign out the other devices.')],
            ['device' => $device],
            ['type' => 'account.new_device'],
            inbox: true,
        ));

        $this->audit->record('auth.new_device_sign_in', $user, $user, after: ['app' => $app, 'device' => $device]);
    }

    /**
     * The account's live sign-ins, newest first. A token swapped for a new
     * one, or past its end, is not listed.
     *
     * @return list<array{id: string, name: string, platform: string|null, signed_in_at: string|null, last_used_at: string|null, current: bool}>
     */
    public function list(User $user, ?int $currentTokenId): array
    {
        return $this->live($user)
            ->orderByDesc('id')
            ->get()
            ->map(fn (PersonalAccessToken $token): array => [
                'id' => (string) $token->getKey(),
                // The phone's model, or its system when the app did not say.
                'name' => (string) ($token->getAttribute('device_model') ?? self::platformName($token->getAttribute('platform'))),
                'platform' => $token->getAttribute('platform'),
                'signed_in_at' => $token->getAttribute('created_at')?->toIso8601String(),
                'last_used_at' => $token->getAttribute('last_used_at')?->toIso8601String(),
                'current' => (int) $token->getKey() === $currentTokenId,
            ])
            ->values()
            ->all();
    }

    /** Sign out one other phone. False when it is not one of this account's live sign-ins. */
    public function revoke(User $user, int $tokenId, ?int $currentTokenId): bool
    {
        if ($tokenId === $currentTokenId) {
            return false;
        }

        $token = $this->live($user)->whereKey($tokenId)->first();

        if ($token === null) {
            return false;
        }

        DB::transaction(function () use ($user, $token): void {
            $this->deleteWithSuccessors($user, $token);
            $this->audit->record('auth.session_revoked', $user, $user, after: ['device' => $token->getAttribute('name')]);
        });

        return true;
    }

    /** Sign out every phone but this one. Returns how many were signed out. */
    public function revokeOthers(User $user, ?int $currentTokenId): int
    {
        return DB::transaction(function () use ($user, $currentTokenId): int {
            $count = $user->tokens()->when($currentTokenId !== null, fn ($q) => $q->whereKeyNot($currentTokenId))->delete();

            $this->audit->record('auth.other_sessions_revoked', $user, $user, after: ['signed_out' => $count]);

            return $count;
        });
    }

    /** @return Builder<PersonalAccessToken> */
    private function live(User $user)
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->id)
            ->whereNull('replaced_by_id')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** A token and any it was swapped for, so a refresh cannot bring the phone back. */
    private function deleteWithSuccessors(User $user, PersonalAccessToken $token): void
    {
        $user->tokens()->where('name', $token->getAttribute('name'))->where('id', '>=', $token->getKey())->delete();
    }

    private static function platformName(?string $platform): string
    {
        return match ($platform) {
            'ios' => 'iPhone',
            'android' => 'Android',
            'huawei' => 'Huawei',
            default => 'TastyLife',
        };
    }

    /**
     * Marks a translation key that is rendered later, per phone, in the
     * person's language (as PushNotifier::translatable does; the key needs
     * its French in lang/fr.json).
     */
    private static function translatable(string $key): string
    {
        return $key;
    }
}
