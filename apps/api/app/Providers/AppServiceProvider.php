<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Providers\H3Index;
use App\Domain\Providers\PhoneMasker;
use App\Domain\Providers\RealtimeTransport;
use App\Domain\Providers\RouteEstimator;
use App\Domain\Providers\SmsSender;
use App\Infrastructure\Dispatch\FfiH3Index;
use App\Infrastructure\Dispatch\H3GridRouteEstimator;
use App\Infrastructure\Dispatch\UnavailableH3Index;
use App\Infrastructure\Providers\NullPhoneMasker;
use App\Infrastructure\Realtime\RedisRealtimeTransport;
use App\Infrastructure\Sms\LoggingSmsSender;
use App\Infrastructure\Sms\UnconfiguredSmsSender;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Response as OpenApiResponse;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(H3Index::class, function (): H3Index {
            $h3 = new FfiH3Index(
                (int) config('dispatch.h3.resolution'),
                config('dispatch.h3.library_path'),
            );

            // Resolved once at boot. If the library is missing, every dispatch
            // call fails loudly rather than quietly degrading to a circular
            // radius that would still be described as H3.
            return $h3->isConfigured() ? $h3 : new UnavailableH3Index;
        });

        /*
         * No road-routing provider is configured for the demo, so ETAs come
         * from H3 grid distance. Every estimate it returns is flagged
         * simulated, so nothing downstream can present it as real routing.
         */
        $this->app->singleton(
            RouteEstimator::class,
            fn ($app): RouteEstimator => new H3GridRouteEstimator($app->make(H3Index::class)),
        );

        /*
         * No masking provider for the demo. NullPhoneMasker returns no number
         * rather than the real one, so a restaurant is never quietly handed a
         * driver's personal phone when the proxy is unavailable.
         */
        $this->app->singleton(PhoneMasker::class, fn (): PhoneMasker => new NullPhoneMasker);

        /*
         * Redis pub/sub for latency; the durable realtime_events rows are
         * what make the polling fallback complete on its own.
         */
        $this->app->singleton(RealtimeTransport::class, fn (): RealtimeTransport => new RedisRealtimeTransport);

        /*
         * SMS, chosen by environment rather than by configuration.
         *
         * Local and testing get LoggingSmsSender, which reports
         * delivered: false so nothing claims a message was sent that never
         * was. Anywhere else gets UnconfiguredSmsSender, which throws.
         *
         * The simulated sender is unreachable outside local and testing by
         * construction - not by a flag, because a flag is exactly what gets
         * copied between environments by accident. A production deployment
         * with no real provider therefore refuses to issue codes at all,
         * which is loud and recoverable; the alternative is issuing codes
         * nobody receives, which is neither.
         *
         * When a real provider is chosen this becomes a third branch selected
         * on SMS_DRIVER, and the credentials live in apps/api/.env - see
         * docs/demo/sms-provider.md for the variable names.
         */
        $this->app->singleton(SmsSender::class, function (): SmsSender {
            if (app()->environment(['local', 'testing'])) {
                return new LoggingSmsSender;
            }

            return new UnconfiguredSmsSender;
        });
    }

    public function boot(): void
    {
        $this->configureRateLimiting();
        $this->configureApiDocumentation();
    }

    /**
     * The OpenAPI document describes the production surface.
     *
     * Demo routes are registered only in local and testing. Without this
     * filter, generating the document on a developer machine - which is where
     * it is generated - would advertise an endpoint that hands out customer
     * handover codes, in a file that is committed, published and handed to
     * integrators. Excluding them by path means the document says the same
     * thing wherever it was produced.
     */
    private function configureApiDocumentation(): void
    {
        Scramble::configure()
            ->routes(fn (Route $route): bool => str_starts_with($route->uri, 'api/v1')
                && ! str_contains($route->uri, '/demo/'))

            /*
             * Say how authentication works, in the document rather than only
             * in its prose. An integrator reading a generated client should
             * not have to be told separately that these endpoints need a
             * token.
             */
            ->withDocumentTransformers(function (OpenApi $document): void {
                $document->secure(SecurityScheme::http('bearer'));
            })

            /*
             * Describe idempotency and the guest routes from the routes
             * themselves.
             *
             * Derived rather than annotated: a route that gains or loses the
             * middleware changes the document on the next export, so the two
             * cannot drift the way hand-written annotations do.
             */
            ->withOperationTransformers(function (Operation $operation, RouteInfo $info): void {
                $middleware = $info->route->gatherMiddleware();

                $idempotency = collect($middleware)
                    ->first(fn ($m): bool => is_string($m) && str_starts_with($m, 'idempotency'));

                if ($idempotency !== null) {
                    $required = $idempotency === 'idempotency:required';

                    $operation->addParameters([
                        Parameter::make('Idempotency-Key', 'header')
                            ->setSchema(Schema::fromType(new StringType))
                            ->required($required)
                            ->description($required
                                ? 'Required. A repeat with the same key and the same request replays the original '
                                    .'response; the same key with a different request is rejected as '
                                    .'IDEMPOTENCY_KEY_REUSED.'
                                : 'Optional. Makes this write safe to retry.'),
                    ]);

                    $operation->addResponse(
                        OpenApiResponse::make(409)->description(
                            'IDEMPOTENCY_KEY_REUSED - this key was already used for a different request.'
                        )
                    );
                }

                // The guest routes, marked as needing no credential rather
                // than inheriting the document-wide requirement.
                if (! collect($middleware)->contains('auth:sanctum')) {
                    $operation->addSecurity([]);
                }
            });
    }

    private function configureRateLimiting(): void
    {
        /*
         * Keyed on the identifier and the IP together. Keying on the
         * identifier alone would let anyone lock a known driver out of their
         * own account by submitting bad passwords for their phone number.
         */
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by($request->input('identifier').'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        /*
         * Asking for a code.
         *
         * Keyed on the phone number and the IP separately: the first stops one
         * number being spammed with messages it did not ask for, the second
         * stops one host walking a range of numbers. Three a minute is
         * generous for a person and useless for a script.
         */
        RateLimiter::for('otp-request', fn (Request $request) => [
            Limit::perMinute(3)->by('phone:'.$request->input('phone')),
            Limit::perMinute(10)->by('ip:'.$request->ip()),
        ]);

        /*
         * Submitting one. Stricter than the per-code attempt limit, which
         * stops guessing at a single code; this stops a host working through
         * many numbers.
         */
        RateLimiter::for('otp-verify', fn (Request $request) => [
            Limit::perMinute(10)->by('phone:'.$request->input('phone')),
            Limit::perMinute(30)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('otp', fn (Request $request) => Limit::perMinute(3)
            ->by($request->input('phone').'|'.$request->ip()));

        RateLimiter::for('location', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));

        /*
         * Handover verification, keyed on the driver.
         *
         * A second line of defence behind the per-delivery attempt limit:
         * that limit stops guessing at one delivery, this stops a device
         * working through many.
         */
        RateLimiter::for('handover', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->id ?: $request->ip()));

        /*
         * Cart pricing, open to guests.
         *
         * Generous, because a customer editing quantities legitimately calls
         * it repeatedly, but bounded: it is an unauthenticated endpoint that
         * runs a menu query and an H3 lookup per call.
         */
        RateLimiter::for('cart', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));

        /*
         * Asking for a handover code.
         *
         * Each call rotates it, so an unbounded loop could invalidate the code
         * a driver was just read out, over and over. Generous enough for a
         * customer whose app restarted, tight enough that it cannot be used
         * to keep a delivery from ever completing.
         */
        RateLimiter::for('handover-issue', fn (Request $request) => Limit::perMinute(5)
            ->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)
            ->by($request->user()?->id ?: $request->ip()));
    }
}
