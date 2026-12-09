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
            '# HELP tastylife_queued_jobs Jobs ready to run and waiting, on every queue.',
            '# TYPE tastylife_queued_jobs gauge',
            "tastylife_queued_jobs {$s['queued_jobs']}",
        ];

        if ($s['redis_memory'] !== null) {
            $lines[] = '# HELP tastylife_redis_memory_used_bytes Memory Redis is using (audit NF-083).';
            $lines[] = '# TYPE tastylife_redis_memory_used_bytes gauge';
            $lines[] = "tastylife_redis_memory_used_bytes {$s['redis_memory']['used_bytes']}";
            $lines[] = '# HELP tastylife_redis_memory_max_bytes Redis memory cap; 0 means none.';
            $lines[] = '# TYPE tastylife_redis_memory_max_bytes gauge';
            $lines[] = "tastylife_redis_memory_max_bytes {$s['redis_memory']['max_bytes']}";
        }

        // The domain-event outbox (audit G-87): events the relay has not
        // published yet, and events it gave up on.
        array_push(
            $lines,
            '# HELP tastylife_outbox_pending Domain events waiting in the outbox to be published to Kafka.',
            '# TYPE tastylife_outbox_pending gauge',
            "tastylife_outbox_pending {$s['outbox']['pending']}",
            '# HELP tastylife_outbox_oldest_pending_seconds How long the oldest waiting domain event has waited.',
            '# TYPE tastylife_outbox_oldest_pending_seconds gauge',
            "tastylife_outbox_oldest_pending_seconds {$s['outbox']['oldest_pending_seconds']}",
            '# HELP tastylife_outbox_dead Domain events set aside after too many failed attempts; they need a person.',
            '# TYPE tastylife_outbox_dead gauge',
            "tastylife_outbox_dead {$s['outbox']['dead']}",
        );

        // Per queue (audit NF-068). A queue that could not be read is left
        // out rather than reported as empty.
        $perQueue = [
            'tastylife_queue_waiting' => ['waiting', 'Jobs ready to run and waiting on this queue.'],
            'tastylife_queue_delayed' => ['delayed', 'Jobs held back until later on this queue (retries, timed releases).'],
            'tastylife_queue_running' => ['running', 'Jobs a worker has taken from this queue and not finished.'],
            'tastylife_queue_oldest_wait_seconds' => ['oldest_wait_seconds', 'How long the oldest job ready to run on this queue has waited.'],
        ];

        foreach ($perQueue as $metric => [$field, $help]) {
            $lines[] = "# HELP {$metric} {$help}";
            $lines[] = "# TYPE {$metric} gauge";

            foreach ($s['queues'] as $queue => $figures) {
                if ($figures[$field] !== null) {
                    $lines[] = sprintf('%s{queue="%s"} %d', $metric, preg_replace('/[^a-z0-9_.-]/i', '_', $queue), $figures[$field]);
                }
            }
        }

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; version=0.0.4']);
    }
}
