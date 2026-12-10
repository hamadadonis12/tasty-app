<?php

declare(strict_types=1);

namespace App\Http\Api\V1\AdminGate;

use App\Application\Accounts\AdminAccessRequests;
use App\Application\Accounts\AdminNetwork;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Jobs\SendAdminAccessLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The admin console's address check, and "Request access"
 * (docs/ops/admin-vpn.md).
 *
 * Only Caddy calls these, on the private network: they answer "not found"
 * when asked by a public name (HideInternalRoutesOnPublicHost), and Caddy
 * hides them on the API's public address. On the admin console's address:
 *
 *   - every request from an address that is not one of the fixed ones or
 *     the VPN is first checked here (Caddy's forward_auth): 204 lets it
 *     through; otherwise the page shown says the address is not allowed and
 *     offers "Request access";
 *   - /_access/request and /_access/confirm reach `ask` and `confirm`.
 *
 * Pages, not JSON, because a person in a browser reads them. A caller that
 * asks for JSON gets the usual error envelope.
 */
final class AdminGateController extends Controller
{
    /** "Request access" forms one address may send per 15 minutes. */
    private const ASKS_PER_QUARTER_HOUR = 5;

    /** Confirmations one address may try per minute. */
    private const CONFIRMS_PER_MINUTE = 10;

    public function __construct(
        private readonly AdminNetwork $network,
        private readonly AdminAccessRequests $requests,
    ) {}

    /**
     * Whether the address may use the admin console: 204 yes, 403 no.
     *
     * Asked by Caddy for each request to the admin console from an address
     * that is not a fixed one or the VPN. Fast: one cache read.
     */
    public function check(Request $request): Response|JsonResponse
    {
        if ($this->network->allows($request->ip())) {
            return response()->noContent()->header('Cache-Control', 'no-store');
        }

        if ($request->expectsJson()) {
            return ApiResponse::error(ErrorCode::AdminNetworkNotAllowed, ['address' => $request->ip()]);
        }

        return $this->page('blocked', $request, status: 403);
    }

    /**
     * "Request access": the same answer whatever the email.
     */
    public function ask(Request $request): Response|JsonResponse
    {
        $key = 'admin-access-ask:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::ASKS_PER_QUARTER_HOUR)) {
            return $this->answer($request, 'limited', 429);
        }

        $email = mb_strtolower(trim((string) $request->input('email', '')));

        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            if ($request->expectsJson()) {
                return ApiResponse::error(ErrorCode::ValidationFailed, ['email' => [__('Enter your email address.')]]);
            }

            return $this->page('blocked', $request, status: 422, error: __('Enter your email address.'));
        }

        RateLimiter::hit($key, 900);

        SendAdminAccessLink::dispatch($email, (string) $request->ip(), $request->userAgent());

        return $this->answer($request, 'sent', 202);
    }

    /**
     * The emailed link, opened: a button to confirm. A page rather than doing
     * it at once, because mail filters open links to check them.
     */
    public function showConfirm(Request $request): Response|JsonResponse
    {
        $token = (string) $request->query('token', '');

        if ($this->requests->forLink($token) === null) {
            return $this->answer($request, 'invalid', 410);
        }

        if ($request->expectsJson()) {
            return ApiResponse::data(['state' => 'confirm']);
        }

        return $this->page('confirm', $request, token: $token);
    }

    public function confirm(Request $request): Response|JsonResponse
    {
        $key = 'admin-access-confirm:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::CONFIRMS_PER_MINUTE)) {
            return $this->answer($request, 'limited', 429);
        }
        RateLimiter::hit($key, 60);

        try {
            $this->requests->confirm((string) $request->input('token', ''), (string) $request->ip());
        } catch (DomainException $e) {
            $message = (string) (collect($e->details)->flatten()->first() ?? $e->getMessage());

            if ($request->expectsJson()) {
                return ApiResponse::error($e->errorCode, $e->details);
            }

            return $this->page('error', $request, status: 422, error: $message);
        }

        return $this->answer($request, 'confirmed', 200);
    }

    private function answer(Request $request, string $state, int $status): Response|JsonResponse
    {
        if ($request->expectsJson()) {
            return $status === 429
                ? ApiResponse::error(ErrorCode::RateLimited)
                : ApiResponse::data(['state' => $state], status: $status);
        }

        return $this->page($state, $request, status: $status);
    }

    private function page(string $state, Request $request, int $status = 200, ?string $error = null, ?string $token = null): Response
    {
        return response()
            ->view('admin-gate.page', [
                'state' => $state,
                'address' => (string) $request->ip(),
                'error' => $error,
                'token' => $token,
                'minutes' => (int) config('admin_network.link_minutes', 15),
                'locale' => app()->getLocale(),
            ], $status)
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex');
    }
}
