<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Accounts\OtpService;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Support\Security\StepUpPasses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Confirm it is you" (enterprise gaps B4). When a risk rule asks for it,
 * checkout answers STEP_UP_REQUIRED; the app then sends a code to the
 * account's own phone, the customer types it, and the pass returned here
 * goes with the retried order as X-Step-Up-Token.
 */
final class StepUpController extends Controller
{
    use ResolvesCustomer;

    public function request(Request $request, OtpService $otp): JsonResponse
    {
        $customer = $this->customer($request);
        $phone = PhoneNumber::parse((string) $customer->getAttribute('phone'));
        $issued = $otp->issue($phone, OtpPurpose::StepUp, ip: $request->ip());

        return ApiResponse::data([
            'sent' => $issued['sent'],
            'phone' => $phone->masked(),
            'expires_at' => $issued['expires_at'],
            'resend_after' => $issued['resend_after'],
            // Shown only where codes are simulated (local and demo builds).
            'code' => $issued['code'],
        ], status: 202);
    }

    public function verify(Request $request, OtpService $otp): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:12']]);

        $customer = $this->customer($request);
        $otp->verify(PhoneNumber::parse((string) $customer->getAttribute('phone')), OtpPurpose::StepUp, $validated['code']);

        return ApiResponse::data([
            /**
             * Send with the retried order as the X-Step-Up-Token header. Good
             * for one order, for ten minutes.
             */
            'step_up_token' => StepUpPasses::issue((int) $request->user()->id),
            'expires_at' => now()->addMinutes(StepUpPasses::MINUTES)->toIso8601String(),
        ]);
    }
}
