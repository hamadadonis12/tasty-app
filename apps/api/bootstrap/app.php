<?php

declare(strict_types=1);

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticatePartner;
use App\Http\Middleware\AuthenticatePos;
use App\Http\Middleware\EnforcesIdempotency;
use App\Http\Middleware\EnforcesPosIdempotency;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\HideInternalRoutesOnPublicHost;
use App\Http\Middleware\MarkDeprecated;
use App\Http\Middleware\RecordRequestMetrics;
use App\Http\Middleware\RememberPhoneLanguage;
use App\Http\Middleware\RequireAllowedAdminNetwork;
use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\RequireTwoFactorForAdmins;
use App\Http\Middleware\ResolvesDriver;
use App\Http\Middleware\ResolvesFleet;
use App\Http\Middleware\ResolvesOptionalCustomer;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\UseReadReplica;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Sentry\Laravel\Integration;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        // Who may join which WebSocket channel. The endpoint that asks is
        // registered in api.php, POST only, behind the usual token auth.
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    // Listeners are listed by hand, in the order they run
    // (App\Providers\ModuleListeners, tracker G-181), not discovered.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            RecordRequestMetrics::class,
            AssignRequestId::class,
            HideInternalRoutesOnPublicHost::class,
            SetLocale::class,
            // No EnsureFrontendRequestsAreStateful (review M2): the API never
            // starts a cookie session, so every credential is a token that
            // "sign out everywhere" can delete. The portals and apps all sign
            // in with device_name and send a bearer token.
        ]);

        // Each phone's push language follows the language its app asks in
        // (tracker N-10). Acts after the route, once the caller is known.
        $middleware->api(append: [RememberPhoneLanguage::class]);

        /*
         * The balancer's own address is not the client's.
         *
         * Behind a load balancer every request arrives from the balancer, so
         * every limit keyed on IP was one limit for the whole country - ten
         * login codes a minute, shared by everybody. TRUSTED_PROXIES lists the
         * balancer's addresses or CIDR ranges; empty trusts nobody, which is
         * right when clients reach the API directly. Never '*': that would let
         * any client choose the IP the rate limiter sees.
         *
         * Read with env() because this runs before configuration is loaded.
         * Under config:cache that still sees real environment variables, which
         * is how a container is given it.
         */
        $proxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES', '')),
        )));

        if ($proxies !== []) {
            $middleware->trustProxies(at: $proxies);
        }

        /*
         * The general limit, applied to every API route.
         *
         * Defined in AppServiceProvider and never switched on, so routes
         * without their own throttle - most of the authenticated surface - had
         * no limit at all. Routes with a tighter limit keep it; this is the
         * floor beneath them.
         */
        $middleware->throttleApi('api');

        /*
         * An API never redirects a guest to a login page.
         *
         * Laravel's default sends an unauthenticated request to the `login`
         * route, which an API-only application does not have - so the request
         * died with RouteNotFoundException and left as a 500 saying
         * "Something went wrong" instead of a 401 saying "sign in". It only
         * showed when the caller omitted `Accept: application/json`, which is
         * exactly what a browser address bar, a webhook and a misconfigured
         * client all do.
         *
         * Returning null keeps the AuthenticationException, which the renderer
         * below turns into a 401 in the usual envelope.
         */
        $middleware->redirectGuestsTo(fn () => null);

        $middleware->alias([
            'active' => EnsureAccountIsActive::class,
            'driver' => ResolvesDriver::class,
            'fleet' => ResolvesFleet::class,
            'admin-two-factor' => RequireTwoFactorForAdmins::class,
            // The admin API only from an address allowed into the admin
            // console (docs/ops/admin-vpn.md).
            'admin-network' => RequireAllowedAdminNetwork::class,
            'feature' => RequireFeature::class,
            'deprecated' => MarkDeprecated::class,
            'idempotency' => EnforcesIdempotency::class,
            // Honours a bearer token on an endpoint that does not require
            // one, so a guest route can still answer a signed-in customer.
            'optional-customer' => ResolvesOptionalCustomer::class,
            // Reports, dashboards and admin lists read the replica (G-81).
            'read-replica' => UseReadReplica::class,
            // The partner API's key and scope check (tracker G-126).
            'partner' => AuthenticatePartner::class,
            // The POS API's key and location check, and its retry safety (docs/integrations/pos-api.md).
            'pos' => AuthenticatePos::class,
            'pos-idempotency' => EnforcesPosIdempotency::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Unhandled exceptions to Sentry, when SENTRY_LARAVEL_DSN is set.
        // Without a DSN this does nothing.
        Integration::handles($exceptions);

        /*
         * One renderer for the whole API.
         *
         * Every failure leaves as {error:{code, message, details, request_id}}
         * with an end-user-safe message. Internal exception text is logged
         * against the request id and never returned - section 10 of the brief
         * forbids showing drivers internal technical errors, and the same rule
         * applies to both portals.
         */
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            // In the caller's language even when no route was reached, so
            // the language middleware never ran (staging report, finding 11).
            if ($request->route() === null) {
                SetLocale::apply($request);
            }

            return match (true) {
                $e instanceof DomainException => ApiResponse::error(
                    $e->errorCode, $e->details, $e->getMessage()
                ),

                $e instanceof H3NotConfiguredException => ApiResponse::error(
                    ErrorCode::DispatchH3Unavailable
                ),

                $e instanceof ValidationException => ApiResponse::error(
                    ErrorCode::ValidationFailed, $e->errors()
                ),

                $e instanceof AuthenticationException => ApiResponse::error(
                    ErrorCode::Unauthenticated
                ),

                /*
                 * Both authorization shapes, or a denial becomes an outage.
                 *
                 * The permission package throws its own exception type, which
                 * fell through to the catch-all and returned 500 - so every
                 * refusal on a role-gated route looked like a server fault to
                 * the client and buried genuine failures in the logs.
                 */
                $e instanceof AuthorizationException,
                $e instanceof UnauthorizedException,
                /*
                 * The framework converts a policy denial into this before any
                 * renderer sees it, so matching AuthorizationException alone
                 * caught nothing: every Gate::authorize() in the API answered
                 * 500. It went unnoticed only because, until the owner
                 * endpoints started using their policies, nothing called one.
                 */
                $e instanceof AccessDeniedHttpException,
                // A signed link that was altered or has expired (feature #41).
                $e instanceof InvalidSignatureException => ApiResponse::error(
                    ErrorCode::Forbidden
                ),

                // Collapsed into one code on purpose: "you may not see this" and
                // "this does not exist" must be indistinguishable, or the API
                // becomes an existence oracle for records the caller cannot read.
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => ApiResponse::error(
                    ErrorCode::NotFound
                ),

                /*
                 * Keeps its own status rather than becoming a 500.
                 *
                 * A wrong verb on a real path is a client mistake and should
                 * say so - collapsing it into a server error would both
                 * mislead the caller and bury a genuine 500 among the noise.
                 */
                $e instanceof MethodNotAllowedHttpException => ApiResponse::error(
                    ErrorCode::MethodNotAllowed
                ),

                /*
                 * Three refusals that are not server faults.
                 *
                 * An expired portal session (419), an oversized upload (413)
                 * and maintenance mode (503) all fell through to the catch-all
                 * and were reported as 500 - telling the client to retry
                 * something that will fail the same way, and filling the error
                 * log with entries that are not errors.
                 */
                $e instanceof TokenMismatchException,
                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 419 => ApiResponse::error(
                    ErrorCode::CsrfTokenMismatch
                ),

                $e instanceof PostTooLargeException,
                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 413 => ApiResponse::error(
                    ErrorCode::PayloadTooLarge
                ),

                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 503 => ApiResponse::error(
                    ErrorCode::Maintenance
                ),

                // Said plainly, with how long to wait (staging report,
                // finding 7): pages showed "Could not load" and nothing else.
                $e instanceof TooManyRequestsHttpException => ApiResponse::error(
                    ErrorCode::RateLimited,
                    ['retry_after_seconds' => $wait = max(1, (int) ($e->getHeaders()['Retry-After'] ?? 60))],
                    trans_choice('Too many requests. Wait :seconds second, then try again.|Too many requests. Wait :seconds seconds, then try again.', $wait, ['seconds' => $wait]),
                ),

                /*
                 * Everything else becomes a generic failure.
                 *
                 * Falling through to the framework's handler let a
                 * QueryException reach the client complete with the SQL, the
                 * bound parameters, the database name and a stack trace of
                 * absolute paths. That is a map of the system handed to
                 * whoever provoked it, and with debug on it happens for any
                 * unanticipated error.
                 *
                 * The detail is logged against the same request_id the caller
                 * is given, so nothing is lost - it is just no longer sent to
                 * them. This applies regardless of APP_DEBUG, because an API
                 * client is not a developer looking at a stack trace page.
                 */
                default => tap(
                    ApiResponse::error(ErrorCode::ServerError),
                    fn ($response) => Log::error('Unhandled API exception', [
                        'request_id' => $request->attributes->get('request_id'),
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                        'path' => $request->path(),
                    ])
                ),
            };
        });
    })->create();
