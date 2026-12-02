<?php

declare(strict_types=1);

namespace App\Application\Monitoring;

use App\Domain\Orders\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * The numbers an on-call person needs, in one place.
 *
 * Read by ops:monitor to decide whether to alert, and by the metrics
 * endpoint for whatever scrapes it.
 */
final class HealthSignals
{
    public function __construct(private readonly RequestMetrics $requests) {}

    /**
     * @return array{window_minutes: int, requests: int, server_errors: int, slow: int, error_rate: float, slow_rate: float, stranded_orders: int, failed_jobs: int, queued_jobs: int}
     */
    public function read(): array
    {
        $window = (int) config('monitoring.window_minutes');
        $traffic = $this->requests->window($window);
        $total = max($traffic['requests'], 1);

        return [
            'window_minutes' => $window,
            ...$traffic,
            'error_rate' => round($traffic['server_errors'] / $total, 4),
            'slow_rate' => round($traffic['slow'] / $total, 4),
            'stranded_orders' => $this->strandedOrders(),
            'failed_jobs' => (int) DB::table('failed_jobs')->where('failed_at', '>=', now()->subMinutes($window))->count(),
            'queued_jobs' => $this->queuedJobs(),
        ];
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

    private function queuedJobs(): int
    {
        // Only the database queue can be counted this way; Redis queues are
        // visible through Horizon or redis-cli instead.
        return config('queue.default') === 'database'
            ? (int) DB::table('jobs')->count()
            : 0;
    }
}
