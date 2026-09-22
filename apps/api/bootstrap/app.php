<?php

declare(strict_types=1);

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureAccountIsActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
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

        $middleware->alias([
            'active' => EnsureAccountIsActive::class,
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

                $e instanceof AuthorizationException => ApiResponse::error(
                    ErrorCode::Forbidden
                ),

                // Collapsed into one code on purpose: "you may not see this" and
                // "this does not exist" must be indistinguishable, or the API
                // becomes an existence oracle for records the caller cannot read.
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => ApiResponse::error(
                    ErrorCode::NotFound
                ),

                $e instanceof TooManyRequestsHttpException => ApiResponse::error(
                    ErrorCode::RateLimited,
                    ['retry_after_seconds' => (int) ($e->getHeaders()['Retry-After'] ?? 60)]
                ),

                default => null,
            };
        });
    })->create();
