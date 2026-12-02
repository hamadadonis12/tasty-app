<?php

declare(strict_types=1);

namespace App\Application\Monitoring;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Per-minute request counters: how many, how many failed on our side, how
 * many were slow.
 *
 * Kept in the cache (Redis in every real deployment) so every web process
 * adds to the same numbers. Buckets expire after an hour; this is a window
 * for alerting and scraping, not a history - that belongs in whatever scrapes
 * /system/metrics.
 */
final class RequestMetrics
{
    public function record(int $status, float $durationMs): void
    {
        $bucket = $this->bucket(now()->getTimestamp());

        try {
            $this->bump("{$bucket}:requests");

            if ($status >= 500) {
                $this->bump("{$bucket}:server_errors");
            }

            if ($durationMs >= (int) config('monitoring.slow_request_ms')) {
                $this->bump("{$bucket}:slow");
            }
        } catch (Throwable) {
            // Counting must never fail a request.
        }
    }

    /** @return array{requests: int, server_errors: int, slow: int} */
    public function window(int $minutes): array
    {
        $totals = ['requests' => 0, 'server_errors' => 0, 'slow' => 0];
        $now = now()->getTimestamp();

        for ($i = 0; $i < $minutes; $i++) {
            $bucket = $this->bucket($now - $i * 60);

            foreach (array_keys($totals) as $name) {
                $totals[$name] += (int) Cache::get("{$bucket}:{$name}", 0);
            }
        }

        return $totals;
    }

    private function bump(string $key): void
    {
        // add() sets the expiry once; increment() alone would leave it unset.
        Cache::add($key, 0, 3600);
        Cache::increment($key);
    }

    private function bucket(int $timestamp): string
    {
        return 'metrics:'.intdiv($timestamp, 60);
    }
}
