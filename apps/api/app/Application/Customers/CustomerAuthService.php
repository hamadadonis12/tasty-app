<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Accounts\OtpService;
use App\Application\Audit\AuditLogger;
use App\Domain\Accounts\Role;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\PendingRegistration;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Customer sign-in and registration.
 *
 * Both routes end the same way - a verified phone number and a bearer token -
 * and neither reveals whether an account exists. "Request a code" behaves
 * identically for a known and an unknown number, because a difference there
 * turns the endpoint into a way of testing which phone numbers are customers.
 */
final class CustomerAuthService
{
    public function __construct(
        private readonly OtpService $otp,
    ) {}

    /**
     * Send a sign-in code.
     *
     * Deliberately does not say whether the number is registered. The response
     * shape is the same either way, and a number with no account simply never
     * receives a usable code.
     */
    public function requestLoginCode(string $phoneInput, ?string $ip = null, ?string $device = null): array
    {
        $phone = PhoneNumber::parse($phoneInput);

        $result = $this->otp->issue($phone, OtpPurpose::Login, ip: $ip, device: $device);

        return $result + ['phone' => $phone->masked()];
    }

    /**
     * Verify a sign-in code and return the customer with a token.
     *
     * @return array{customer: Customer, token: string}
     */
    public function verifyLoginCode(string $phoneInput, string $code, string $deviceName): array
    {
        $phone = PhoneNumber::parse($phoneInput);

        $this->otp->verify($phone, OtpPurpose::Login, $code);

        $customer = Customer::wherePhone($phone->e164)->first();

        if ($customer === null) {
            /*
             * The code was right and there is no account.
             *
             * Only reachable by someone who controls the handset, so nothing
             * is leaked by saying so here - and saying so is the only way they
             * learn to register rather than retrying forever.
             */
            throw DomainException::of(ErrorCode::NotFound, [
                'hint' => 'no_account',
            ], __('There is no TastyLife account for this number yet.'));
        }

        // No new sign-in for a suspended account (audit G-169).
        $account = $customer->getRelationValue('user') ?? $customer->user()->first();
        if ($account instanceof User && $account->isSuspended()) {
            throw DomainException::of(ErrorCode::AccountSuspended, ['reason' => $account->getAttribute('suspended_reason')]);
        }

        $token = $this->issueToken($customer, $deviceName);

        return ['customer' => $customer->fresh(), 'token' => $token];
    }

    /**
     * Start a registration and send a verification code.
     */
    public function beginSignup(array $attributes, ?string $ip = null): array
    {
        $phone = PhoneNumber::parse($attributes['phone']);

        /*
         * No "already registered" answer here (audit G-143).
         *
         * Saying "that number has an account" or "that email is in use" to
         * whoever asks told a stranger who is a customer. The request now
         * looks the same either way; whether the number or email is taken is
         * said only after the code is verified - to the person holding the
         * phone - in verifySignup.
         */
        $pending = DB::transaction(function () use ($attributes, $phone): PendingRegistration {
            // Any earlier attempt for this number is abandoned, so a half
            // finished signup does not compete with the new one.
            PendingRegistration::wherePhone($phone->e164)
                ->whereNull('completed_at')
                ->update(['expires_at' => now()]);

            return PendingRegistration::create([
                'first_name' => $attributes['first_name'],
                'last_name' => $attributes['last_name'],
                'email' => mb_strtolower($attributes['email']),
                'phone' => $phone->e164,
                'address' => $attributes['address'] ?? null,
                'terms_version' => $attributes['terms_version'] ?? null,
                'terms_accepted_at' => isset($attributes['terms_version']) ? now() : null,
                'heard_from' => $attributes['heard_from'] ?? null,
                'expires_at' => now()->addMinutes((int) config('otp.registration_ttl_minutes')),
            ]);
        });

        /*
         * Outside the transaction above, so the code is sent only once the
         * registration it belongs to is committed. If issuing is refused - a
         * cooldown, a lockout - the registration is abandoned rather than left
         * live without a code anyone could enter.
         */
        try {
            $result = $this->otp->issue($phone, OtpPurpose::Signup, $pending->id, $ip);
        } catch (\Throwable $e) {
            $pending->forceFill(['expires_at' => now()])->save();

            throw $e;
        }

        return $result + [
            'registration_id' => $pending->public_id,
            'phone' => $phone->masked(),
        ];
    }

    /**
     * Verify a registration code, create the customer and their first address.
     *
     * @return array{customer: Customer, token: string, address: ?CustomerAddress}
     */
    public function verifySignup(string $phoneInput, string $code, string $deviceName, string $registrationId): array
    {
        $phone = PhoneNumber::parse($phoneInput);

        $record = $this->otp->verify($phone, OtpPurpose::Signup, $code);

        $pending = PendingRegistration::find($record->pending_registration_id);

        /*
         * The code must belong to the registration this person started.
         *
         * Anyone could restart the sign-up for a number with their own name
         * and email; the real owner then received the code for *that*
         * registration and, by typing it, created the stranger's account on
         * their phone (audit G-168). Checked after the code, so a guessed id
         * reveals nothing.
         */
        if ($pending === null || ! $pending->isLive() || ! hash_equals((string) $pending->public_id, $registrationId)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'code' => [__('This registration has expired. Please start again.')],
            ]);
        }

        return DB::transaction(function () use ($pending, $phone, $deviceName): array {
            // Re-checked inside the transaction: the address could have been
            // claimed between the code being sent and being verified.
            // Said only now, to whoever holds the phone (audit G-143).
            if (Customer::wherePhone($phone->e164)->exists()) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'phone' => [__('This number already has an account. Sign in instead.')],
                    'hint' => 'use_login',
                ]);
            }

            // An email someone else gave is no reason to refuse (review L8):
            // it is contact details, never verified and not unique.

            $customer = Customer::create([
                'first_name' => $pending->first_name,
                'last_name' => $pending->last_name,
                'name' => trim($pending->first_name.' '.$pending->last_name),
                'email' => $pending->email,
                'phone' => $phone->e164,
                // Only ever set here, by a verified code.
                'phone_verified_at' => now(),
                'terms_version' => $pending->getAttribute('terms_version'),
                'terms_accepted_at' => $pending->getAttribute('terms_accepted_at'),
                'heard_from' => $pending->getAttribute('heard_from'),
            ]);

            $address = null;

            if (is_array($pending->address) && isset($pending->address['lat'], $pending->address['lng'])) {
                $address = $this->createAddress($customer, $pending->address, makeDefault: true);
            }

            $pending->forceFill(['completed_at' => now()])->save();

            /*
             * The token first, then the snapshot.
             *
             * issueToken creates the User row and writes user_id back onto the
             * customer; taking `fresh()` before it ran returned a customer with
             * no account attached, which then looked like the role assignment
             * having failed.
             */
            $token = $this->issueToken($customer, $deviceName);

            return [
                'customer' => $customer->fresh(),
                'token' => $token,
                'address' => $address,
            ];
        });
    }

    /**
     * Create an address, deriving its H3 cell server-side.
     */
    public function createAddress(Customer $customer, array $attributes, bool $makeDefault = false): CustomerAddress
    {
        return DB::transaction(function () use ($customer, $attributes, $makeDefault): CustomerAddress {
            $address = CustomerAddress::create([
                'customer_id' => $customer->id,
                'label' => $attributes['label'] ?? 'Home',
                'address' => $attributes['address'],
                'commune' => $attributes['commune'] ?? null,
                'neighbourhood' => $attributes['neighbourhood'] ?? null,
                'building' => $attributes['building'] ?? null,
                'unit' => $attributes['unit'] ?? null,
                'floor' => $attributes['floor'] ?? null,
                'landmark' => $attributes['landmark'] ?? null,
                'instructions' => $attributes['instructions'] ?? null,
                'lat' => (float) $attributes['lat'],
                'lng' => (float) $attributes['lng'],
                // h3_cell is derived by the model on save. Never accepted from
                // a client: it decides which restaurants are reachable.
            ]);

            $isFirst = $customer->addresses()->count() === 1;

            if ($makeDefault || $isFirst) {
                $this->makeDefault($customer, $address);
            }

            return $address->fresh();
        });
    }

    public function makeDefault(Customer $customer, CustomerAddress $address): void
    {
        DB::transaction(function () use ($customer, $address): void {
            CustomerAddress::where('customer_id', $customer->id)->update(['is_default' => false]);
            $address->forceFill(['is_default' => true])->save();
            $customer->forceFill(['default_address_id' => $address->id])->save();
        });
    }

    /**
     * A bearer token, carried by a customer account rather than a staff one.
     *
     * Customers get a User row because that is what Sanctum authenticates, and
     * it carries the suspension machinery every other role already relies on -
     * a suspended customer loses access on their next request like anyone else.
     */
    /** The placeholder address a customer's login account carries. */
    public static function loginEmailFor(Customer $customer): string
    {
        return $customer->public_id.'@customers.tastylife.local';
    }

    private function issueToken(Customer $customer, string $deviceName): string
    {
        $user = $customer->user;

        if ($user === null) {
            /*
             * A customer account never takes over a staff account.
             *
             * `users.phone` and `users.email` are unique, so a driver or an
             * owner signing up as a customer with their own number used to hit
             * the constraint and get a 500. Linking the two accounts instead
             * would be worse: whoever briefly controlled that SIM could sign
             * in through the customer code flow and be handed a token for the
             * staff account, skipping its password entirely.
             *
             * So the customer's login identity stays on `customers.phone`,
             * which is what the code flow checks, and the shared `users` row
             * claims the phone and the email only when nobody else holds them.
             * Matching on email is never done at all - an email address is
             * not something this flow has verified.
             */
            $phoneTaken = User::wherePhone((string) $customer->phone)->exists();
            /*
             * Never the customer's real email (audit NF-011). Claiming it here
             * blocked that person from ever being invited as owner or staff,
             * and let anyone block a future owner by signing up with their
             * address. The real address stays on the customer record.
             */
            $email = self::loginEmailFor($customer);

            $user = User::create([
                'name' => $customer->name,
                'email' => $email,
                'phone' => $phoneTaken ? null : $customer->phone,
                // Never used: customers authenticate by SMS. A random secret
                // means there is no password to guess or to leak.
                'password' => Str::random(64),
                // Deliberately no email_verified_at. Nothing here verified the
                // address - the code went to the phone - and recording it as
                // verified would let a later feature trust it.
            ]);

            $user->assignRole(Role::Customer->value);
            $customer->forceFill(['user_id' => $user->id])->save();
        }

        // One live token per device, so a lost handset cannot keep working.
        $user->tokens()->where('name', $deviceName)->delete();

        $plain = $user->createToken($deviceName)->plainTextToken;

        self::keepNewestTokens($user);

        return $plain;
    }

    /** How many sign-ins one customer may hold at once (review L9). */
    public const LIVE_TOKENS_PER_CUSTOMER = 10;

    /** Retire all but the newest few tokens, so sign-ins cannot pile up. */
    private static function keepNewestTokens(User $user): void
    {
        $keep = $user->tokens()->orderByDesc('id')->limit(self::LIVE_TOKENS_PER_CUSTOMER)->pluck('id');
        $user->tokens()->whereNotIn('id', $keep)->delete();
    }

    /**
     * The successor a swapped token was given, kept encrypted until the
     * retry window closes, so a repeat inside it gets the same one.
     */
    private static function keepSuccessor(PersonalAccessToken $old, int $id, string $plain, \DateTimeInterface|string $rotatedAt): void
    {
        $until = Carbon::parse($rotatedAt)->addSeconds(self::RETRY_WINDOW_SECONDS);

        if ($until->isFuture()) {
            Cache::put(self::successorKey($old), Crypt::encryptString(json_encode(['id' => $id, 'token' => $plain], JSON_THROW_ON_ERROR)), $until);
        }
    }

    /** @return array{id: int, token: string}|null */
    private static function keptSuccessor(PersonalAccessToken $old): ?array
    {
        $kept = Cache::get(self::successorKey($old));

        try {
            $value = is_string($kept) ? json_decode(Crypt::decryptString($kept), true, flags: JSON_THROW_ON_ERROR) : null;
        } catch (\Throwable) {
            return null;
        }

        return is_array($value) && is_int($value['id'] ?? null) && is_string($value['token'] ?? null)
            ? ['id' => $value['id'], 'token' => $value['token']]
            : null;
    }

    private static function successorKey(PersonalAccessToken $old): string
    {
        return 'token-successor:'.$old->getKey();
    }

    /** How long a replaced token keeps working (see refreshToken). */
    public const REFRESH_GRACE_MINUTES = 5;

    /** Two swaps of one token this close together are one app asking twice (see refreshToken). */
    public const RETRY_WINDOW_SECONDS = 60;

    /**
     * Swap the token a phone is using for a new one, so a customer who uses
     * the app stays signed in.
     *
     * Tokens end thirty days after they were issued (config/sanctum.php). The
     * app asks for a new one every few days; the new token starts its own
     * thirty days and keeps the device name, so the next sign-in on that phone
     * still replaces it. A phone nobody opens for thirty days is still signed
     * out.
     *
     * The old token is not deleted but given a few minutes to live. A reply
     * lost on a bad connection would otherwise leave the phone holding a token
     * that no longer works; this way it still has a working one and simply
     * asks again next time.
     *
     * @return array{token: string, expires_at: string|null}
     */
    public function refreshToken(User $user, PersonalAccessToken $current): array
    {
        /*
         * Reuse detection (review L9). A token already swapped can be swapped
         * again honestly in two ways, and neither may sign the customer out
         * (PR #53 review, finding 4):
         *  - the app asked twice at once (two screens, a quick switch back
         *    to the app): within RETRY_WINDOW_SECONDS of the first swap,
         *    the same successor is handed out again, so whichever reply the
         *    app stores works;
         *  - the reply was lost: later on, if no successor has been used, the
         *    unused ones are replaced by a new one.
         * After the window, a swap of a token whose successor has been used
         * means two holders, one of them not the customer: every sign-in of
         * that device ends and is audited.
         *
         * Inside the window nothing new is minted (PR #60 review, finding 4).
         * Each repeat used to issue another 30-day token, as many as anyone
         * holding the old token asked for, and the newest-ten trim then
         * pushed the customer's other phones out, unrecorded. Now a repeat
         * gets the successor already issued - kept, encrypted, for the
         * window - and is recorded. Should that copy be gone (a cache
         * restart), one more successor at most is issued; past that the
         * repeat is refused without ending anything. A swap never trims the
         * customer's other sign-ins: it does not add a device.
         */
        $outcome = DB::transaction(function () use ($user, $current): array {
            /** @var PersonalAccessToken|null $locked */
            $locked = $user->tokens()->whereKey($current->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                // Deleted meanwhile (signed out, or its device's sign-ins ended).
                return ['outcome' => 'gone'];
            }

            $name = (string) $locked->getAttribute('name');
            $successors = $user->tokens()->where('name', $name)->where('id', '>', $locked->getKey());
            $rotatedAt = $locked->getAttribute('rotated_at');

            $repeat = $rotatedAt !== null && now()->subSeconds(self::RETRY_WINDOW_SECONDS)->lt($rotatedAt);

            if ($repeat) {
                // Asked again within the window: the same successor. One
                // signed out meanwhile is not brought back.
                $kept = self::keptSuccessor($locked);

                if ($kept !== null) {
                    return (clone $successors)->whereKey($kept['id'])->exists()
                        ? ['outcome' => 'repeated', 'token' => $kept['token']]
                        : ['outcome' => 'revoked'];
                }

                // Its copy is gone: one more successor at most, beside a
                // live one.
                $live = (clone $successors)->count();

                if ($live !== 1) {
                    return ['outcome' => $live === 0 ? 'revoked' : 'refused'];
                }
            } elseif ($rotatedAt === null) {
                // Any other token of this device is an older branch: it goes.
                $user->tokens()->where('name', $name)->whereKeyNot($locked->getKey())->delete();
            } elseif ((clone $successors)->whereNotNull('last_used_at')->exists()) {
                $user->tokens()->where('name', $name)->delete();

                return ['outcome' => 'reused'];
            } else {
                // A lost reply: its unused successors go, a new one comes.
                (clone $successors)->delete();
            }

            $new = $user->createToken($name);
            // Still the same phone, for the signed-in devices list (B4).
            $new->accessToken->forceFill([
                'install_id' => $locked->getAttribute('install_id'),
                'platform' => $locked->getAttribute('platform'),
                'device_model' => $locked->getAttribute('device_model'),
            ])->save();

            $grace = now()->addMinutes(self::REFRESH_GRACE_MINUTES);
            $expires = $locked->getAttribute('expires_at');

            $locked->forceFill([
                'expires_at' => $expires === null || $grace->lt($expires) ? $grace : $expires,
                // The first swap's time is kept, so the retry window does not slide.
                'rotated_at' => $rotatedAt ?? now(),
                'replaced_by_id' => $new->accessToken->getKey(),
            ])->save();

            self::keepSuccessor($locked, (int) $new->accessToken->getKey(), $new->plainTextToken, $rotatedAt ?? now());

            return ['outcome' => $repeat ? 'repeated' : 'issued', 'token' => $new->plainTextToken];
        });

        if (in_array($outcome['outcome'], ['repeated', 'refused', 'revoked'], true)) {
            // Usually the app asking twice; recorded so a replay is visible.
            app(AuditLogger::class)->record('customer.token_refresh_repeated', $user, $user, 'refresh_token_'.$outcome['outcome']);
        }

        if ($outcome['outcome'] === 'reused') {
            app(AuditLogger::class)->record('customer.token_reuse_detected', $user, $user, 'refresh_token_reused');
        }

        if (! in_array($outcome['outcome'], ['issued', 'repeated'], true)) {
            throw DomainException::of(ErrorCode::Unauthenticated, message: __('Your session has ended. Please sign in again.'));
        }

        $token = (string) $outcome['token'];

        $minutes = (int) config('sanctum.expiration', 0);

        return [
            'token' => $token,
            'expires_at' => $minutes > 0 ? now()->addMinutes($minutes)->toIso8601String() : null,
        ];
    }
}
