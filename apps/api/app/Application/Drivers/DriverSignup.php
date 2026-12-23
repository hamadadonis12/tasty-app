<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Accounts\OtpService;
use App\Application\Audit\AuditLogger;
use App\Domain\Accounts\Role;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Drivers\KycStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Someone applying to deliver for TastyLife.
 *
 * Two steps, like a customer's: the application is held while a code goes to
 * the phone, and the account exists only once that code comes back. The new
 * driver can sign in at once, but their KYC status is pending, so they cannot
 * go online or receive an offer until an administrator has checked the
 * documents they upload next.
 *
 * The password is hashed before it is held, so the pending application never
 * contains it in a usable form.
 *
 * Each application is held under a random id that only its sender receives.
 * Starting an application for someone else's number therefore cannot
 * overwrite or delete theirs, and the code they receive can only finish the
 * application they sent (audit: driver sign-up takeover).
 */
final class DriverSignup
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, phone: string, email?: ?string, password: string, vehicle: array{type: string, plate?: ?string, model?: ?string}}  $attributes
     * @return array<string, mixed>
     */
    public function begin(array $attributes, ?string $ip = null): array
    {
        $phone = PhoneNumber::parse($attributes['phone']);

        /*
         * No "already has an account" / "email in use" answer here (audit
         * NF-003). This endpoint is public, and those answers let anyone
         * confirm which phones and emails - admins and owners included - have
         * accounts. Both are checked after the code, for the phone's holder.
         */
        $email = isset($attributes['email']) ? mb_strtolower(trim($attributes['email'])) : null;

        $ttl = now()->addMinutes((int) config('otp.registration_ttl_minutes'));
        $applicationId = Str::random(40);

        Cache::put($this->key($phone, $applicationId), [
            'name' => trim($attributes['name']),
            'email' => $email,
            'password_hash' => Hash::make($attributes['password']),
            'vehicle' => $attributes['vehicle'],
        ], $ttl);

        try {
            $result = $this->otp->issue($phone, OtpPurpose::DriverSignup, ip: $ip);
        } catch (\Throwable $e) {
            Cache::forget($this->key($phone, $applicationId));

            throw $e;
        }

        return $result + ['phone' => $phone->masked(), 'application_id' => $applicationId];
    }

    /**
     * @return array{driver: Driver, token: string}
     */
    public function complete(string $phoneInput, string $code, string $deviceName, string $applicationId): array
    {
        $phone = PhoneNumber::parse($phoneInput);

        // Checked before the code is spent, so a wrong id cannot burn the
        // real applicant's code.
        if (! Cache::has($this->key($phone, $applicationId))) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'code' => [__('This application has expired. Please start again.')],
            ]);
        }

        $this->otp->verify($phone, OtpPurpose::DriverSignup, $code);

        $application = Cache::pull($this->key($phone, $applicationId));

        if ($application === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'code' => [__('This application has expired. Please start again.')],
            ]);
        }

        return DB::transaction(function () use ($application, $phone, $deviceName): array {
            // Taken between the two steps: refuse rather than hit the unique
            // constraint with a 500.
            if (User::wherePhone($phone->e164)->lockForUpdate()->exists()) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'phone' => [__('This number already has an account. Sign in instead.')],
                    'hint' => 'use_login',
                ]);
            }

            $user = User::forceCreate([
                'name' => $application['name'],
                /*
                 * Never the address the applicant typed (review L6): nothing
                 * verified it, and users.email is unique, so claiming it here
                 * blocked its real holder from being invited as an owner or
                 * administrator. Drivers sign in by phone; the sign-in account
                 * gets an address nobody can receive mail at, and the one
                 * given is kept on the driver as contact details.
                 */
                'email' => 'driver-'.Str::uuid().'@drivers.tastylife.invalid',
                'phone' => $phone->e164,
                'password' => $application['password_hash'],
            ]);
            $user->assignRole(Role::Driver->value);

            $driver = Driver::create([
                'user_id' => $user->id,
                'managed_by' => 'tastylife',
                'kyc_status' => KycStatus::Pending,
                'availability' => 'offline',
                'contact_email' => $application['email'],
            ]);

            $driver->vehicles()->create([
                'type' => $application['vehicle']['type'],
                'plate' => $application['vehicle']['plate'] ?? null,
                'model' => $application['vehicle']['model'] ?? null,
                'active' => true,
            ]);

            $this->audit->record('driver.signed_up', $driver, $user);

            // A fleet that added this number before the driver had the app
            // gets them now (portal redesign, Dec 2026).
            app(Fleets::class)->joinFromInvite($driver, $phone->e164);

            return [
                'driver' => $driver->fresh(['user', 'vehicles']),
                'token' => $user->createToken($deviceName)->plainTextToken,
            ];
        });
    }

    private function key(PhoneNumber $phone, string $applicationId): string
    {
        return 'driver-signup:'.hash('sha256', $phone->e164.'|'.$applicationId);
    }
}
