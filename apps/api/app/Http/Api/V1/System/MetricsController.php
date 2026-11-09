<?php

declare(strict_types=1);

namespace App\Http\Api\V1\System;

use App\Application\Monitoring\HealthSignals;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The health signals in Prometheus text format, for a scraper.
 *
 * Behind a bearer token of its own (METRICS_TOKEN) rather than a user
 * session; without one configured it answers 404, as if absent.
 */
final class MetricsController extends Controller
{
    public function __invoke(Request $request, HealthSignals $health): Response
    {
        $token = (string) config('monitoring.metrics_token');

        if ($token === '' || ! hash_equals($token, (string) $request->bearerToken())) {
            abort(404);
        }

        $s = $health->read();
        $w = $s['window_minutes'];

        $lines = [
            "# HELP tastylife_http_requests API requests in the last {$w} minutes.",
            '# TYPE tastylife_http_requests gauge',
            "tastylife_http_requests {$s['requests']}",
            "# HELP tastylife_http_server_errors API responses with status 5xx in the last {$w} minutes.",
            '# TYPE tastylife_http_server_errors gauge',
            "tastylife_http_server_errors {$s['server_errors']}",
            "# HELP tastylife_http_slow_requests API requests slower than the threshold in the last {$w} minutes.",
            '# TYPE tastylife_http_slow_requests gauge',
            "tastylife_http_slow_requests {$s['slow']}",
            '# HELP tastylife_stranded_orders Ready orders with nobody carrying them past the threshold.',
            '# TYPE tastylife_stranded_orders gauge',
            "tastylife_stranded_orders {$s['stranded_orders']}",
            "# HELP tastylife_failed_jobs Queued jobs that failed in the last {$w} minutes.",
            '# TYPE tastylife_failed_jobs gauge',
            "tastylife_failed_jobs {$s['failed_jobs']}",
            '# HELP tastylife_queued_jobs Jobs waiting on the database queue.',
            '# TYPE tastylife_queued_jobs gauge',
            "tastylife_queued_jobs {$s['queued_jobs']}",
        ];

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; version=0.0.4']);
    }
}
