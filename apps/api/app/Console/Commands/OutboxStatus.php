<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Events\OutboxRelay;
use Illuminate\Console\Command;

/**
 * How the outbox is doing, for a person and for the relay's health check:
 * fails when an event has waited longer than --max-age seconds or when any
 * was set aside as dead.
 *
 * --ignore-dead is for a liveness probe (the Helm chart's outbox relay):
 * restarting the relay does not bring a dead event back, so a dead one must
 * not restart it over and over. Dead events raise an alert instead
 * (OutboxDeadEvents in deploy/monitoring/prometheus/alerts.yml).
 */
final class OutboxStatus extends Command
{
    protected $signature = 'outbox:status
        {--max-age=300 : Oldest acceptable waiting event, in seconds}
        {--ignore-dead : Judge only the waiting events}';

    protected $description = 'Show the domain-event outbox backlog';

    public function handle(): int
    {
        $backlog = OutboxRelay::backlog();

        $this->line("Waiting: {$backlog['pending']} (oldest {$backlog['oldest_pending_seconds']} s). Set aside: {$backlog['dead']}.");

        $healthy = ($this->option('ignore-dead') || $backlog['dead'] === 0)
            && $backlog['oldest_pending_seconds'] <= (int) $this->option('max-age');

        return $healthy ? self::SUCCESS : self::FAILURE;
    }
}
