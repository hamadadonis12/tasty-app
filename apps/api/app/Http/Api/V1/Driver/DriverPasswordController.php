<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\OtpService;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * A driver who forgot their password (audit NF-106).
 *
 * Drivers sign in with their phone and a password, and had no way back in
 * without calling support. A code goes to the phone on file; with it, a new
 * password is set and every other sign-in is ended.
 *
 * The first step answers the same way whether or not the number belongs to
 * a driver, so it cannot be used to find out who drives for TastyLife.
 */
final class DriverPasswordController extends Controller
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly AuditLogger $audit,
    ) {}

    public function forgot(Request $request): JsonResponse
    {
        $validated = $request->validate(['phone' => ['required', 'string', 'max:24']]);

        $phone = PhoneNumber::parse($validated['phone']);
        $code = null;
        $isDriver = $this->driverFor($phone) !== null;

        try {
            /*
             * Every number gets a code record (review L7). One that is not a
             * driver's gets a stand-in nobody is sent, so that a wrong code at
             * the next step answers "attempts left" for every number alike,
             * instead of "ask for a new code" for numbers that are not
             * drivers'.
             */
            $issued = $this->otp->issue($phone, OtpPurpose::DriverPasswordReset, ip: $request->ip(), send: $isDriver);
            $code = $issued['code'];
        } catch (DomainException $e) {
            /*
             * A code was sent a moment ago, or the number is locked after
             * wrong guesses. Saying "please wait" only for drivers' numbers
             * told anyone who asked twice which numbers are drivers'
             * (RM-49): the answer is the same as for any other number,
             * and no new code goes out.
             */
            if ($e->errorCode !== ErrorCode::RateLimited) {
                throw $e;
            }
        }

        return ApiResponse::data([
            'message' => __('If that number belongs to a driver, a code is on its way.'),
            // Shown only where codes are simulated (local and demo builds).
            'code' => $code,
        ], status: 202);
    }

    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'code' => ['required', 'string', 'max:10'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $phone = PhoneNumber::parse($validated['phone']);
        $user = $this->driverFor($phone);

        // Checked whatever the outcome, so a wrong number and a wrong code
        // look the same.
        $this->otp->verify($phone, OtpPurpose::DriverPasswordReset, $validated['code']);

        if ($user === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['code' => [__('That code is not correct.')]]);
        }

        DB::transaction(function () use ($user, $validated): void {
            $user->forceFill(['password' => Hash::make($validated['password'])])->save();
            // Every phone that was signed in has to sign in again.
            $user->tokens()->delete();
            $this->audit->record('driver.password_reset', $user, $user);
        });

        return ApiResponse::data(['message' => __('Your password is set. Sign in with it now.')]);
    }

    private function driverFor(PhoneNumber $phone): ?User
    {
        $user = User::where('phone', $phone->e164)->first();

        return $user !== null && Driver::where('user_id', $user->id)->exists() && $user->suspended_at === null ? $user : null;
    }
}
