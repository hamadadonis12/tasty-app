<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Risk\RiskCheckpoints;
use App\Application\Risk\RiskContext;
use App\Application\Risk\RiskEvents;
use App\Application\Risk\RiskRules;
use App\Domain\Customers\PhoneNumber;
use App\Support\Security\BlindIndex;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The trust and safety checks on the routes where they matter (enterprise
 * gaps B4), before the controller runs:
 *
 * - `checkout` (placing an order): blocks, velocity, app integrity. A
 *   "hold" is passed on to RiskRules::orderPlaced, which holds the order.
 * - `signup` (starting a sign-up, which sends a code): blocks, sign-up and
 *   code velocity. Counted as a code request when it succeeds.
 * - `otp_request` (asking for a sign-in or password code): blocks, code
 *   velocity. Counted when it succeeds.
 * - `sign_in` (typing the code, or a password): blocks, app integrity.
 * - `signup_verify` (finishing a sign-up): as sign_in, and counted as a
 *   sign-up when it succeeds.
 *
 * Usage: ->middleware(RiskCheckpoint::class.':otp_request').
 */
final class RiskCheckpoint
{
    public function __construct(
        private readonly RiskCheckpoints $checkpoints,
        private readonly RiskEvents $events,
        private readonly RiskRules $rules,
    ) {}

    public function handle(Request $request, Closure $next, string $moment, string $app = 'customer'): Response
    {
        $context = RiskContext::fromRequest($request);
        $userId = $request->user()?->getAuthIdentifier();
        $customer = null;

        if ($moment === 'checkout' && is_int($userId)) {
            $customer = $this->rules->customerOf($userId);
            $phone = $customer['phone'] ?? null;
        } else {
            $phone = self::typedPhone($request);
        }

        $checkpoint = $moment === 'signup_verify' ? 'sign_in' : $moment;
        $verdict = $this->checkpoints->check($checkpoint, $context, $phone, is_int($userId) ? $userId : null, $app, $customer['customer_id'] ?? null);

        if ($moment === 'checkout') {
            $request->attributes->set('risk.checkout', $verdict);
        }

        $response = $next($request);

        if ($response->getStatusCode() < 400) {
            $kind = match ($moment) {
                'signup', 'otp_request' => 'otp_request',
                'signup_verify' => 'signup',
                default => null,
            };

            if ($kind !== null) {
                $this->events->record($kind, $context, BlindIndex::phone($phone));
            }
        }

        return $response;
    }

    /** The number typed into the form, in E.164, or null when it does not parse. */
    private static function typedPhone(Request $request): ?string
    {
        $typed = $request->input('phone');

        if (! is_string($typed) || trim($typed) === '') {
            return null;
        }

        try {
            return PhoneNumber::parse($typed)->e164;
        } catch (Throwable) {
            // The controller answers a malformed number with its own message.
            return null;
        }
    }
}
