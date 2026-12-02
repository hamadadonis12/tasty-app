<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Proof the queue workers are processing jobs (audits NF-069, NF-070).
 *
 * Sent every minute by the scheduler, once to each named queue; a worker's
 * health check asks how long ago one was last handled on the queues it
 * serves. A worker process that is alive but stuck looked healthy before.
 */
final class WorkerHeartbeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $lane = 'default')
    {
        $this->onQueue($lane);
    }

    public static function cacheKey(string $queue): string
    {
        return 'ops:heartbeat:queue:'.$queue;
    }

    public function handle(): void
    {
        $now = now()->getTimestamp();

        // Any worker at all, for the check without --queue.
        Cache::put('ops:heartbeat:worker', $now, now()->addHour());
        Cache::put(self::cacheKey($this->lane), $now, now()->addHour());
    }
}
