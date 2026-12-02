<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Proof the queue worker is processing jobs (audit NF-069).
 *
 * Sent every minute by the scheduler; the worker's health check asks how
 * long ago one was last handled. A worker process that is alive but stuck
 * looked healthy before.
 */
final class WorkerHeartbeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Cache::put('ops:heartbeat:worker', now()->getTimestamp(), now()->addHour());
    }
}
