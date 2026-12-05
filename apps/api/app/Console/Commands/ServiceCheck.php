<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\WorkerHeartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Health check for the background services (audit NF-069).
 *
 * Docker restarts a container whose check fails, and `tl ps` shows it as
 * unhealthy - before this the worker, the scheduler and Reverb had no check
 * at all, so a stuck one looked fine until customers noticed.
 *
 *   scheduler  ran its heartbeat in the last 3 minutes
 *   worker     handled a heartbeat job in the last 5 minutes; with --queue,
 *              on each of those queues (audit NF-070)
 *   reverb     accepts connections on its port
 */
final class ServiceCheck extends Command
{
    protected $signature = 'ops:service-check {service : scheduler, worker or reverb} {--port= : Reverb port, when not the configured one} {--queue=* : For the worker: the queues it serves}';

    protected $description = 'Exit non-zero when a background service is not doing its job';

    public function handle(): int
    {
        return match ($this->argument('service')) {
            'scheduler' => $this->recent('ops:heartbeat:scheduler', 180),
            'worker' => $this->worker(),
            'reverb' => $this->listening((int) ($this->option('port') ?: config('reverb.servers.reverb.port', 8080))),
            default => $this->unknown(),
        };
    }

    private function worker(): int
    {
        /** @var list<string> $queues */
        $queues = array_values(array_filter((array) $this->option('queue'), 'is_string'));

        if ($queues === []) {
            return $this->recent('ops:heartbeat:worker', 300);
        }

        foreach ($queues as $queue) {
            if ($this->recent(WorkerHeartbeat::cacheKey($queue), 300, $queue) !== self::SUCCESS) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function recent(string $key, int $seconds, ?string $queue = null): int
    {
        // Redis hands a stored number back as a string ("1733390000"); the
        // array store the tests use keeps the int. Both are a timestamp.
        $last = Cache::get($key);

        if (! is_numeric($last) || (int) $last < now()->getTimestamp() - $seconds) {
            $this->error($queue === null
                ? "No heartbeat in the last {$seconds} seconds."
                : "No heartbeat on the {$queue} queue in the last {$seconds} seconds.");

            return self::FAILURE;
        }

        $this->line('ok');

        return self::SUCCESS;
    }

    private function listening(int $port): int
    {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 2);

        if ($socket === false) {
            $this->error("Nothing is listening on port {$port}.");

            return self::FAILURE;
        }

        fclose($socket);
        $this->line('ok');

        return self::SUCCESS;
    }

    private function unknown(): int
    {
        $this->error('Unknown service. Use scheduler, worker or reverb.');

        return self::INVALID;
    }
}
