<?php

declare(strict_types=1);

namespace App\Application\Monitoring;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\Log;

/**
 * How much work is waiting on each queue, and for how long (audit NF-068).
 *
 * The old figure counted only the database queue and said 0 for Redis, which
 * is what the live server uses - so a stuck or dead worker showed up only
 * once orders were stranded, and late sign-in codes raised nothing at all.
 *
 * For every queue in config('queue.names'):
 *
 *   waiting             jobs ready to run now
 *   delayed             jobs held back until later (retries, timed releases)
 *   running             jobs a worker has taken and not finished
 *   oldest_wait_seconds how long the oldest job ready to run has been waiting
 *                       (0 when nothing waits)
 *
 * A queue that cannot be read (Redis down) is reported with null figures, so
 * the metrics endpoint still answers and ops:monitor can say so.
 */
final class QueueBacklog
{
    public function __construct(private readonly QueueFactory $queues) {}

    /**
     * @return array<string, array{waiting: int|null, delayed: int|null, running: int|null, oldest_wait_seconds: int|null}>
     */
    public function read(): array
    {
        $connection = $this->queues->connection();
        $now = now()->getTimestamp();
        $report = [];

        foreach ($this->names() as $name) {
            try {
                $oldest = method_exists($connection, 'creationTimeOfOldestPendingJob')
                    ? $connection->creationTimeOfOldestPendingJob($name)
                    : null;

                $report[$name] = [
                    'waiting' => (int) (method_exists($connection, 'pendingSize') ? $connection->pendingSize($name) : $connection->size($name)),
                    'delayed' => (int) (method_exists($connection, 'delayedSize') ? $connection->delayedSize($name) : 0),
                    'running' => (int) (method_exists($connection, 'reservedSize') ? $connection->reservedSize($name) : 0),
                    'oldest_wait_seconds' => is_numeric($oldest) ? max(0, $now - (int) $oldest) : 0,
                ];
            } catch (\Throwable $e) {
                Log::warning('A queue could not be measured.', ['queue' => $name, 'error' => $e->getMessage()]);
                $report[$name] = ['waiting' => null, 'delayed' => null, 'running' => null, 'oldest_wait_seconds' => null];
            }
        }

        return $report;
    }

    /** @return list<string> */
    public function names(): array
    {
        $names = array_values(array_filter((array) config('queue.names', ['default']), 'is_string'));

        return $names === [] ? ['default'] : $names;
    }
}
