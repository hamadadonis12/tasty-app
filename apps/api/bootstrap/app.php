<?php

declare(strict_types=1);

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnforcesIdempotency;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\ResolvesDriver;
use App\Http\Middleware\ResolvesOptionalCustomer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            AssignRequestId::class,
            EnsureFrontendRequestsAreStateful::class,
        ]);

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
            'idempotency' => EnforcesIdempotency::class,
            // Honours a bearer token on an endpoint that does not require
            // one, so a guest route can still answer a signed-in customer.
            'optional-customer' => ResolvesOptionalCustomer::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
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
                $e instanceof UnauthorizedException => ApiResponse::error(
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

                $e instanceof TooManyRequestsHttpException => ApiResponse::error(
                    ErrorCode::RateLimited,
                    ['retry_after_seconds' => (int) ($e->getHeaders()['Retry-After'] ?? 60)]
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
