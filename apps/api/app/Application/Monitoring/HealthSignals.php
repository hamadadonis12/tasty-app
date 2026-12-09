<?php

declare(strict_types=1);

namespace App\Application\Monitoring;

use App\Application\Events\OutboxRelay;
use App\Domain\Orders\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * The numbers an on-call person needs, in one place.
 *
 * Read by ops:monitor to decide whether to alert, and by the metrics
 * endpoint for whatever scrapes it.
 */
final class HealthSignals
{
    public function __construct(
        private readonly RequestMetrics $requests,
        private readonly QueueBacklog $backlog,
    ) {}

    /**
     * @return array{window_minutes: int, requests: int, server_errors: int, slow: int, error_rate: float, slow_rate: float, stranded_orders: int, failed_jobs: int, queued_jobs: int, queues: array<string, array{waiting: int|null, delayed: int|null, running: int|null, oldest_wait_seconds: int|null}>, redis_memory: array{used_bytes: int, max_bytes: int}|null, outbox: array{pending: int, oldest_pending_seconds: int, dead: int}}
     */
    public function read(): array
    {
        $window = (int) config('monitoring.window_minutes');
        $traffic = $this->requests->window($window);
        $total = max($traffic['requests'], 1);
        $queues = $this->backlog->read();

        return [
            'window_minutes' => $window,
            ...$traffic,
            'error_rate' => round($traffic['server_errors'] / $total, 4),
            'slow_rate' => round($traffic['slow'] / $total, 4),
            'stranded_orders' => $this->strandedOrders(),
            'failed_jobs' => (int) DB::table('failed_jobs')->where('failed_at', '>=', now()->subMinutes($window))->count(),
            // Every job waiting to run, on every queue (audit NF-068).
            'queued_jobs' => array_sum(array_map(fn (array $q): int => (int) $q['waiting'], $queues)),
            'queues' => $queues,
            'redis_memory' => $this->redisMemory(),
            // Domain events waiting for the relay, and those set aside as
            // dead (audit G-87): the relay's own health, seen from outside.
            'outbox' => OutboxRelay::backlog(),
        ];
    }

    /**
     * Redis's memory use against its cap (audit NF-083). The live Redis
     * refuses writes rather than drop queued jobs when full, so this is what
     * warns before it gets there. Null when Redis is not in use or cannot be
     * read; a Redis with no cap reports max_bytes 0.
     *
     * @return array{used_bytes: int, max_bytes: int}|null
     */
    private function redisMemory(): ?array
    {
        if (! in_array('redis', [config('queue.default'), config('cache.default'), config('session.driver')], true)) {
            return null;
        }

        try {
            /** @var array<string, mixed> $info */
            $info = (array) Redis::connection()->command('info', ['memory']);
        } catch (\Throwable) {
            return null;
        }

        // predis groups the answer by section; phpredis does not.
        $memory = isset($info['Memory']) && is_array($info['Memory']) ? $info['Memory'] : $info;

        return isset($memory['used_memory'])
            ? ['used_bytes' => (int) $memory['used_memory'], 'max_bytes' => (int) ($memory['maxmemory'] ?? 0)]
            : null;
    }

    /**
     * Ready orders nobody is carrying or being asked to carry, older than the
     * threshold - the same definition as the admin "awaiting dispatch" queue.
     * Automatic dispatch retries these; one still here after ten minutes means
     * dispatch is failing, not just slow.
     */
    private function strandedOrders(): int
    {
        $threshold = now()->subMinutes((int) config('monitoring.alerts.stranded_order_minutes'));
        $waiting = fn ($d) => $d
            ->whereNull('driver_id')
            ->whereDoesntHave('offers', fn ($o) => $o
                ->where('status', 'offered')->where('expires_at', '>', now()));

        return Order::query()
            ->where(fn ($q) => $q
                // Ready and waiting...
                ->where(fn ($r) => $r
                    ->where('status', OrderStatus::Ready->value)
                    ->where('ready_at', '<=', $threshold)
                    ->where(fn ($w) => $w->whereDoesntHave('delivery')->orWhereHas('delivery', $waiting)))
                // ...or reassigned and taken by nobody since (audit NF-034).
                ->orWhere(fn ($r) => $r
                    ->whereIn('status', [OrderStatus::Dispatched->value, OrderStatus::PickedUp->value])
                    ->whereHas('delivery', fn ($d) => $waiting($d)->where('created_at', '<=', $threshold))))
            ->count();
    }
}
