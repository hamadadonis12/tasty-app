<?php

declare(strict_types=1);

namespace App\Http\Api\V1\System;

use App\Domain\Providers\H3Index;
use App\Domain\Providers\RouteEstimator;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Public readiness endpoint.
 *
 * Reports whether the pieces dispatch depends on are working, without saying
 * anything about why they are not - a health probe is reachable by anyone, and
 * a detailed failure here would describe the internals to a stranger. The
 * detail lives in `artisan dispatch:check`, which needs shell access.
 */
final class HealthController extends Controller
{
    /**
     * Readiness: may this instance take traffic?
     *
     * Answers 503 when anything a request depends on is down, so a load
     * balancer stops sending traffic here instead of sending it to fail.
     */
    public function __invoke(): JsonResponse
    {
        $h3 = app(H3Index::class);
        $h3Ready = $this->safely(fn (): bool => $h3->isConfigured()
            && preg_match('/^[0-9a-f]{15}$/', $h3->latLngToCell(-4.3167, 15.3, (int) config('dispatch.h3.resolution'))) === 1);

        $databaseReady = $this->safely(fn (): bool => DB::connection()->getPdo() !== null);

        /*
         * Redis too. It carries the cache, the queue, the rate limits and the
         * realtime push - with it down, every rate-limited endpoint fails, so
         * an instance that cannot reach it is not ready, whatever the
         * database says.
         */
        $redisReady = $this->safely(fn (): bool => $this->redisAnswers());

        $ready = $h3Ready && $databaseReady && $redisReady;

        if (! config('monitoring.public_health_detail')) {
            return ApiResponse::data([
                'status' => $ready ? 'ready' : 'degraded',
                'version' => config('app.version'),
            ], status: $ready ? 200 : 503);
        }

        return ApiResponse::data([
            'version' => config('app.version'),
            'status' => $ready ? 'ready' : 'degraded',
            'dispatch_available' => $h3Ready,
            'database' => $databaseReady ? 'ok' : 'unavailable',
            'redis' => $redisReady ? 'ok' : 'unavailable',

            /*
             * Named so no consumer can mistake a grid approximation for road
             * routing. The estimator says of itself that it is simulated.
             */
            'route_estimator' => [
                'name' => app(RouteEstimator::class)->name(),
                'simulated' => ! app(RouteEstimator::class)->isConfigured()
                    || app(RouteEstimator::class)->name() === 'h3-grid',
            ],
        ], status: $ready ? 200 : 503);
    }

    /**
     * Liveness: is this process able to answer at all?
     *
     * Deliberately checks nothing outside the process. A liveness probe that
     * fails when the database is down makes an orchestrator restart every
     * healthy web container at once during a database outage, which turns one
     * incident into two.
     */
    public function live(): JsonResponse
    {
        return ApiResponse::data(['status' => 'alive']);
    }

    private function redisAnswers(): bool
    {
        $pong = Redis::connection()->ping();

        // predis answers with a Status object, phpredis with true or "+PONG".
        return $pong === true || in_array(strtoupper(trim((string) $pong, '+')), ['PONG', 'OK'], true);
    }

    private function safely(callable $probe): bool
    {
        try {
            return (bool) $probe();
        } catch (Throwable) {
            return false;
        }
    }
}
