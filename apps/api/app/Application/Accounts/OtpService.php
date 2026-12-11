<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Application\Audit\AuditLogger;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Providers\SmsSender;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Jobs\SendOtpSms;
use App\Models\OtpCode;
use App\Support\Security\KnownSignIns;
use App\Support\Security\Recognition;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Issuing and checking one-time codes.
 *
 * The rules here are the whole of customer account security, because a code is
 * the only thing standing between a phone number and an account:
 *
 *   - generated server-side with a cryptographic source
 *   - stored only as a hash
 *   - short-lived, single-use, attempt-limited
 *   - a resend invalidates the previous code rather than adding a second live one
 *   - never written to a log, never returned by a production response
 */
final class OtpService
{
    public function __construct(
        private readonly SmsSender $sms,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Issue a code and send it.
     *
     * @return array{sent: ?bool, queued: bool, simulated: bool, provider: string, expires_at: string, resend_after: string, code: ?string}
     */
    public function issue(
        PhoneNumber $phone,
        OtpPurpose $purpose,
        ?int $pendingRegistrationId = null,
        ?string $ip = null,
        bool $send = true,
        ?string $device = null,
    ): array {
        // Codes cost money to send. Only countries TastyLife operates in are
        // served, so a script cannot run up an SMS bill to premium foreign
        // numbers (audit G-146).
        $allowed = array_filter(array_map('trim', explode(',', (string) config('otp.allowed_country_codes'))));

        if ($allowed !== [] && ! collect($allowed)->contains(fn (string $cc): bool => str_starts_with($phone->e164, '+'.$cc))) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'phone' => [__('Sign-in codes can only be sent to numbers in the countries TastyLife serves.')],
            ]);
        }

        $ip = $this->requester($ip);

        /*
         * Too many wrong codes lock the number for the address that guessed
         * them, not for everyone (review L3). A lock on the number itself let
         * any stranger keep its owner from signing in: ask for a code, send
         * five wrong ones, repeat. The guessed code is dead either way, so
         * guessing stays bounded by how many codes a number can be sent.
         */
        if (($until = $this->lockedUntil($phone, $purpose, $ip)) !== null) {
            throw DomainException::of(ErrorCode::RateLimited, [
                'retry_after_seconds' => max(1, $until - now()->getTimestamp()),
            ], __('Too many incorrect codes. Please wait before asking for a new one.'));
        }

        /*
         * The number's ceiling, the bill's guard when addresses change: a few
         * codes per number and kind of code to phones and addresses that have
         * never signed in with it - 8 every 6 hours by default. Hard, so
         * guessing stays bounded (PR #53 review, finding 3). The phone and
         * the exact address that signed in with the number before are not
         * counted, so a stranger using it up never keeps the owner from
         * getting a code there (review L3, PR #60 review, finding 3).
         *
         * The trade-off (PR #60 review): it used to be 30 a day. Thirty
         * requests from three addresses then kept every new phone from
         * getting a code for that number for up to a day. Now the strangers'
         * allowance is smaller and renews every few hours: about the same
         * bill at most (32 a day), but a stranger who stops can hold a new
         * phone back for 6 hours at most, and only one that has never signed
         * in with the number - the customer's own phone, which the app names
         * by its install id, always gets its code. Holding a new phone back
         * for longer would need someone to keep sending requests, paid for
         * by TastyLife up to that bound.
         *
         * Claimed before the code is made, atomically, and handed back if no
         * code goes out (cooldown, lock). The wait given to a stranger is
         * coarse - whole hours - so it cannot be used to time requests to the
         * moment a slot opens (finding 2).
         */
        $known = KnownSignIns::recognise('otp:'.$phone->e164, $ip, $device ?? KnownSignIns::deviceOf(request()));
        $ceiling = in_array($known, [Recognition::Device, Recognition::Address], true) ? null : $this->ceilingKey($phone, $purpose);

        if ($ceiling !== null && RateLimiter::hit($ceiling, 3600 * (int) config('otp.unknown_window_hours')) > (int) config('otp.unknown_per_phone')) {
            RateLimiter::decrement($ceiling);

            throw DomainException::of(ErrorCode::RateLimited, [
                'retry_after_seconds' => 3600 * max(1, (int) ceil(RateLimiter::availableIn($ceiling) / 3600)),
            ], __('Please wait a moment before asking for another code.'));
        }

        try {
            [$record, $code] = DB::transaction(function () use ($phone, $purpose, $pendingRegistrationId, $ip): array {
                $existing = $this->liveCodeFor($phone, $purpose);

                /*
                 * Resend cooldown.
                 *
                 * Without it, "resend" is a free SMS button: expensive, and an
                 * easy way to make someone's phone unusable.
                 */
                if ($existing !== null) {
                    $cooldown = (int) config('otp.resend_cooldown_seconds');
                    $elapsed = $existing->created_at->diffInSeconds(now());

                    if ($elapsed < $cooldown) {
                        throw DomainException::of(ErrorCode::RateLimited, [
                            'retry_after_seconds' => (int) ceil($cooldown - $elapsed),
                        ], __('Please wait a moment before asking for another code.'));
                    }

                    // A new code replaces the old one rather than joining it, so
                    // only ever one is guessable at a time.
                    $existing->forceFill(['consumed_at' => now()])->save();
                }

                $code = $this->generateCode();

                $record = OtpCode::create([
                    'phone' => $phone->e164,
                    'purpose' => $purpose,
                    'code_hash' => Hash::make($code),
                    'expires_at' => now()->addSeconds((int) config('otp.ttl_seconds')),
                    'pending_registration_id' => $pendingRegistrationId,
                    'ip_address' => $ip,
                ]);

                return [$record, $code];
            });
        } catch (\Throwable $e) {
            if ($ceiling !== null) {
                RateLimiter::decrement($ceiling);
            }

            throw $e;
        }

        /*
         * A stand-in code nobody receives (review L7). Driver password reset
         * issues one for a number that is not a driver's, so that "wrong
         * code" answers - attempts left, lock-out - are the same for every
         * number and cannot be used to find out who drives for TastyLife.
         * Its code is random and never sent, so it can never be entered.
         */
        if (! $send) {
            return [
                'sent' => null,
                'queued' => $this->sms->isConfigured(),
                'simulated' => false,
                'provider' => $this->sms->name(),
                ...$this->timing($record),
                'code' => null,
            ];
        }

        /*
         * Sent after the commit, not inside it.
         *
         * Inside the transaction an SMS provider's round trip held the row
         * locks for its whole duration - and if anything after the send rolled
         * back, the customer received a code that had never been saved and
         * could never be accepted.
         */
        $message = sprintf(
            $purpose->smsTemplate(),
            $code,
            max(1, (int) round(((int) config('otp.ttl_seconds')) / 60)),
        );

        /*
         * A real provider is called from a worker, with retries; the response
         * then says the message is queued rather than claiming it arrived.
         *
         * Anything else runs inline, on purpose. The simulated sender used
         * locally must answer here so the demo can show the code, and an
         * unconfigured production deployment must refuse here - before the
         * customer is told anything - rather than accept the request and fail
         * silently in a worker.
         */
        if ($this->sms->isConfigured()) {
            SendOtpSms::dispatch($phone->e164, $message);

            return [
                'sent' => null,
                'queued' => true,
                'simulated' => false,
                'provider' => $this->sms->name(),
                ...$this->timing($record),
                'code' => $this->exposeCode() ? $code : null,
            ];
        }

        try {
            $result = $this->sms->send($phone->e164, $message);
        } catch (\Throwable $e) {
            // A code nobody received must not stay live. Inside the old
            // transaction a failed send rolled it back; now that the send
            // follows the commit, the row is removed here instead.
            $record->delete();

            throw $e;
        }

        return [
            // The honest answer, not "we've sent you a code" regardless.
            'sent' => $result['delivered'],
            'queued' => false,
            'simulated' => $result['simulated'],
            'provider' => $result['provider'],
            ...$this->timing($record),
            // Only where explicitly allowed, and never in production - see
            // exposeCode().
            'code' => $this->exposeCode() ? $code : null,
        ];
    }

    /**
     * Check a submitted code and consume it.
     *
     * @return OtpCode the consumed record, so a caller can read its
     *                 pending_registration_id
     */
    public function verify(PhoneNumber $phone, OtpPurpose $purpose, string $submitted, ?string $ip = null, ?string $device = null): OtpCode
    {
        $ip = $this->requester($ip);

        // An address that guessed wrong too often waits out its lock before
        // it may guess at the next code too (review L3).
        if (($until = $this->lockedUntil($phone, $purpose, $ip)) !== null) {
            throw DomainException::of(ErrorCode::RateLimited, [
                'retry_after_seconds' => max(1, $until - now()->getTimestamp()),
            ], __('Too many incorrect codes. Ask for a new one in a few minutes.'));
        }

        $outcome = DB::transaction(function () use ($phone, $purpose, $submitted): array {
            $record = OtpCode::wherePhone($phone->e164)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                return ['ok' => false, 'code' => ErrorCode::ValidationFailed, 'details' => [
                    'code' => [__('Ask for a new code.')],
                ]];
            }

            if ($record->isLocked()) {
                return ['ok' => false, 'code' => ErrorCode::RateLimited, 'details' => [], 'locked' => true];
            }

            if ($record->expires_at->isPast()) {
                return ['ok' => false, 'code' => ErrorCode::ValidationFailed, 'details' => [
                    'code' => [__('That code has expired. Ask for a new one.')],
                ]];
            }

            if (! $this->matches($submitted, $record, $phone)) {
                $record->increment('attempts');
                $record->refresh();

                $locked = $record->attempts >= (int) config('otp.max_attempts');

                if ($locked) {
                    $record->forceFill(['locked_at' => now()])->save();
                }

                return [
                    'ok' => false,
                    'new_lock' => $locked,
                    'code' => $locked ? ErrorCode::RateLimited : ErrorCode::ValidationFailed,
                    'details' => ['attempts_remaining' => $record->attemptsRemaining()],
                    'locked' => $locked,
                    'record' => $record,
                ];
            }

            // Single use. Consumed inside the same transaction as the check, so
            // two requests carrying the same correct code cannot both succeed.
            $record->forceFill(['consumed_at' => now()])->save();

            return ['ok' => true, 'record' => $record];
        });

        if ($outcome['ok'] === true) {
            // The phone too: the apps send its install id with the code.
            KnownSignIns::remember('otp:'.$phone->e164, $ip, $device ?? KnownSignIns::deviceOf(request()));

            return $outcome['record'];
        }

        // Audited outside the transaction so the record survives the refusal.
        if ($outcome['locked'] ?? false) {
            $minutes = (int) config('otp.lockout_minutes');

            // Only the address whose guess locked the code is held back; one
            // that merely tried a code someone else had already burned is not.
            if ($outcome['new_lock'] ?? false) {
                Cache::put($this->lockKey($phone, $purpose, $ip), now()->addMinutes($minutes)->getTimestamp(), now()->addMinutes($minutes));
            }

            $this->audit->record(
                action: 'customer.otp.locked',
                reason: 'otp_locked_too_many_attempts',
                after: ['phone' => $phone->masked()],
            );

            throw DomainException::of(
                ErrorCode::RateLimited,
                $outcome['details'],
                __('Too many incorrect codes. Ask for a new one in a few minutes.'),
            );
        }

        throw DomainException::of($outcome['code'], $outcome['details'], __('That code is not correct.'));
    }

    /** @return array{expires_at: string, resend_after: string} */
    private function timing(OtpCode $record): array
    {
        return [
            'expires_at' => Carbon::parse($record->getAttribute('expires_at'))->toIso8601String(),
            'resend_after' => Carbon::parse($record->getAttribute('created_at'))
                ->addSeconds((int) config('otp.resend_cooldown_seconds'))->toIso8601String(),
        ];
    }

    /**
     * The address a request came from. Callers that have the request pass
     * it; the rest are inside one, so the current request answers.
     */
    private function requester(?string $ip): string
    {
        return $ip ?? (string) request()->ip();
    }

    /** When this address's lock on this number ends, or null when it has none. */
    private function lockedUntil(PhoneNumber $phone, OtpPurpose $purpose, string $ip): ?int
    {
        $until = Cache::get($this->lockKey($phone, $purpose, $ip));

        // Redis hands numbers back as text.
        return is_numeric($until) && (int) $until > now()->getTimestamp() ? (int) $until : null;
    }

    private function lockKey(PhoneNumber $phone, OtpPurpose $purpose, string $ip): string
    {
        return 'otp-lock:'.hash('sha256', $phone->e164.'|'.$purpose->value.'|'.$ip);
    }

    private function ceilingKey(PhoneNumber $phone, OtpPurpose $purpose): string
    {
        return 'otp-sent-unknown:'.hash('sha256', $phone->e164.'|'.$purpose->value);
    }

    private function liveCodeFor(PhoneNumber $phone, OtpPurpose $purpose): ?OtpCode
    {
        return OtpCode::wherePhone($phone->e164)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->whereNull('locked_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
    }

    /**
     * Whether the submitted code opens this record.
     *
     * In demo sign-in mode (config/otp.php) any code of the configured length
     * does, because nobody could have received the real one. The mode only
     * holds while no SMS provider is configured: a deployment that can send
     * codes always checks them, so connecting a provider ends the demo
     * behaviour without anyone having to remember the flag.
     */
    private function matches(string $submitted, OtpCode $record, PhoneNumber $phone): bool
    {
        if (self::demoModeAllowed() && ! $this->sms->isConfigured()) {
            $accepted = preg_match('/^\d{'.(int) config('otp.length').'}$/', $submitted) === 1;

            if ($accepted) {
                Log::warning('Demo sign-in: code accepted without checking.', ['to' => $phone->masked()]);
            }

            return $accepted;
        }

        return Hash::check($submitted, $record->code_hash);
    }

    /**
     * A production server refuses to start with either sign-in shortcut
     * switched on (QA TL-059).
     *
     * Both are already ignored there (exposeCode, demoModeAllowed); this
     * makes the mistake loud instead of silent, so a settings file copied
     * from staging is caught at the deploy rather than trusted. Called when
     * the application boots.
     */
    public static function refuseUnsafeProductionSettings(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $on = array_keys(array_filter([
            'OTP_EXPOSE_IN_RESPONSES' => (bool) config('otp.expose_in_responses'),
            'OTP_DEMO_ACCEPT_ANY_CODE' => (bool) config('otp.demo_accept_any_code'),
        ]));

        if ($on !== []) {
            throw new \RuntimeException(implode(' and ', $on).' must be false in production: sign-in codes would be shown or not checked. Remove it from the production settings.');
        }
    }

    /**
     * Demo sign-in is never honoured in production, whatever the setting says.
     *
     * A production server holds real customers; accepting any code there lets
     * anyone who knows a phone number sign in as that customer (audit N-01).
     */
    public static function demoModeAllowed(): bool
    {
        return (bool) config('otp.demo_accept_any_code') && ! app()->environment('production');
    }

    /**
     * random_int, not rand: this is a credential.
     */
    private function generateCode(): string
    {
        $length = (int) config('otp.length');
        $max = (10 ** $length) - 1;

        return str_pad((string) random_int(0, $max), $length, '0', STR_PAD_LEFT);
    }

    /**
     * Whether a response may carry the code.
     *
     * The environment check is first and is not configurable. Setting
     * OTP_EXPOSE_IN_RESPONSES on a production deployment changes nothing,
     * because a flag is exactly the kind of thing that gets copied between
     * environments by accident.
     *
     * Staging may, when its own settings say so: it sends no SMS (SMS_DRIVER
     * is "log"), so a tester on a TestFlight build would otherwise have no way
     * to sign in. Its data are demo data, and the app labels the code as
     * simulated.
     */
    private function exposeCode(): bool
    {
        return app()->environment(['local', 'testing', 'staging']) && config('otp.expose_in_responses');
    }
}
