<?php

declare(strict_types=1);

namespace App\Http\Api\V1\System;

use App\Domain\Providers\H3Index;
use App\Domain\Providers\RouteEstimator;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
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
    public function __invoke(): JsonResponse
    {
        $h3 = app(H3Index::class);
        $h3Ready = $this->safely(fn (): bool => $h3->isConfigured()
            && preg_match('/^[0-9a-f]{15}$/', $h3->latLngToCell(-4.3167, 15.3, (int) config('dispatch.h3.resolution'))) === 1);

        $databaseReady = $this->safely(fn (): bool => DB::connection()->getPdo() !== null);

        $ready = $h3Ready && $databaseReady;

        return ApiResponse::data([
            'status' => $ready ? 'ready' : 'degraded',
            'dispatch_available' => $h3Ready,
            'database' => $databaseReady ? 'ok' : 'unavailable',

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

    private function safely(callable $probe): bool
    {
        try {
            return (bool) $probe();
        } catch (Throwable) {
            return false;
        }
    }
}
