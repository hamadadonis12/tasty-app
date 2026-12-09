<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Two-factor sign-in with an authenticator app.
 *
 * Turning it on is two steps - a secret is issued, then confirmed with a code
 * from the app - so a half-finished setup never locks anyone out. Signing in
 * with it is two steps too: the password answers with a short-lived
 * challenge instead of a token, and the token comes only with a valid code
 * or one of the recovery codes shown when two-factor was turned on.
 */
final class TwoFactor
{
    private const CHALLENGE_TTL_SECONDS = 300;

    private const CHALLENGE_ATTEMPTS = 5;

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{secret: string, otpauth_uri: string} */
    public function begin(User $user, string $password): array
    {
        /*
         * "Already on" is answered before the password is looked at, so the
         * answer never tells the caller whether the password was right
         * (review L2).
         */
        if ($user->hasTwoFactor()) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'two_factor' => [__('Two-factor sign-in is already on. Turn it off first to set it up again.')],
            ]);
        }

        if (! Hash::check($password, (string) $user->getAuthPassword())) {
            $this->audit->record('auth.two_factor.setup_refused', $user, $user);

            throw DomainException::of(ErrorCode::ValidationFailed, [
                'password' => [__('That password is not correct.')],
            ]);
        }

        $secret = Totp::newSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();

        return ['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->email)];
    }

    /** @return array<int, string> the recovery codes, shown this once */
    public function confirm(User $user, string $code): array
    {
        return DB::transaction(function () use ($user, $code): array {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($user->two_factor_secret === null || $user->hasTwoFactor()) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['code' => [__('Start two-factor setup first.')]]);
            }

            $step = Totp::verify($user->two_factor_secret, $code);

            if ($step === null) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['code' => [__('That code is not correct.')]]);
            }

            $recovery = collect(range(1, 8))->map(fn (): string => Str::lower(Str::random(5).'-'.Str::random(5)))->all();

            $user->forceFill([
                'two_factor_confirmed_at' => now(),
                'two_factor_last_step' => $step,
                'two_factor_recovery_codes' => array_map(fn (string $c): string => Hash::make($c), $recovery),
            ])->save();

            $this->audit->record('auth.two_factor.enabled', $user, $user);

            return $recovery;
        });
    }

    public function disable(User $user, string $password, string $code): void
    {
        if (! Hash::check($password, $user->password) || ! $this->acceptCode($user, $code)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['code' => [__('That code is not correct.')]]);
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();

        $this->audit->record('auth.two_factor.disabled', $user, $user);
    }

    /** Called after a correct password, in place of issuing a token. */
    public function challenge(User $user, string $deviceName): string
    {
        $id = Str::random(48);

        Cache::put($this->key($id), ['user' => $user->id, 'device' => $deviceName, 'attempts' => 0], self::CHALLENGE_TTL_SECONDS);

        return $id;
    }

    /** @return array{user: User, device: string} */
    public function answer(string $challenge, string $code): array
    {
        $pending = Cache::get($this->key($challenge));

        if ($pending === null) {
            throw DomainException::of(ErrorCode::Unauthenticated, message: __('This sign-in has expired. Enter your password again.'));
        }

        $user = User::find($pending['user']);

        /*
         * Each try is counted before the code is checked, with an atomic
         * increment (audit NF-015). Reading the count, checking, then writing
         * it back let parallel requests all see the same count and try far
         * more than five codes per password.
         */
        $attempts = Cache::increment($this->key($challenge).':attempts');

        if ($attempts === 1) {
            Cache::put($this->key($challenge).':attempts', 1, self::CHALLENGE_TTL_SECONDS);
        }

        if ($attempts > self::CHALLENGE_ATTEMPTS) {
            Cache::forget($this->key($challenge));

            throw DomainException::of(ErrorCode::Unauthenticated, message: __('This sign-in has expired. Enter your password again.'));
        }

        if ($user === null || $user->isSuspended() || ! $this->acceptCode($user, $code)) {
            // Five wrong codes and the password has to be entered again, so
            // guessing a six-digit code means guessing the password each time.
            if ($attempts >= self::CHALLENGE_ATTEMPTS) {
                Cache::forget($this->key($challenge));
            }

            throw DomainException::of(ErrorCode::ValidationFailed, ['code' => [__('That code is not correct.')]]);
        }

        Cache::forget($this->key($challenge).':attempts');

        Cache::forget($this->key($challenge));

        return ['user' => $user, 'device' => $pending['device']];
    }

    /**
     * An authenticator code, or one recovery code - which is then used up.
     */
    private function acceptCode(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (! $user->hasTwoFactor()) {
                return false;
            }

            $step = Totp::verify($user->two_factor_secret, $code, $user->two_factor_last_step);

            if ($step !== null) {
                $user->forceFill(['two_factor_last_step' => $step])->save();

                return true;
            }

            $codes = $user->two_factor_recovery_codes ?? [];

            foreach ($codes as $index => $hash) {
                if (Hash::check(Str::lower(trim($code)), $hash)) {
                    unset($codes[$index]);
                    $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
                    $this->audit->record('auth.two_factor.recovery_code_used', $user, $user, after: ['remaining' => count($codes)]);

                    return true;
                }
            }

            return false;
        });
    }

    private function key(string $challenge): string
    {
        return 'two-factor-challenge:'.hash('sha256', $challenge);
    }
}
