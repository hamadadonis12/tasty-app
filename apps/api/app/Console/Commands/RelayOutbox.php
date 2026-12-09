<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Events\DomainEvents;
use App\Application\Events\OutboxRelay;
use Illuminate\Console\Command;
use Throwable;

/**
 * Publishes domain events from the outbox to Kafka (audits G-87, G-181).
 *
 * Runs as its own long-lived container (outbox-relay in deploy/compose.yml).
 * Only one relay publishes at a time; another started beside it waits as a
 * standby and takes over when the first stops. Stops cleanly on SIGTERM,
 * after the round in hand.
 */
final class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay
        {--once : Publish one round and stop}
        {--max-time=0 : Stop after this many seconds (0 = run until stopped)}';

    protected $description = 'Publish domain events from the outbox to Kafka';

    private bool $stopping = false;

    public function handle(OutboxRelay $relay): int
    {
        if (! DomainEvents::enabled()) {
            $this->info('Domain events are off (KAFKA_BROKERS is not set): nothing to publish.');

            return self::SUCCESS;
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stopping = true);
            pcntl_signal(SIGINT, fn () => $this->stopping = true);
        }

        $started = time();
        $maxTime = (int) $this->option('max-time');
        $once = (bool) $this->option('once');
        $expired = fn (): bool => $this->stopping || ($maxTime > 0 && time() - $started >= $maxTime);
        $idle = max(10, (int) config('events.outbox.idle_sleep_ms', 250)) * 1000;

        while (! OutboxRelay::claimLeadership()) {
            if ($once || $expired()) {
                $this->info('Another relay is publishing.');

                return self::SUCCESS;
            }
            usleep(2_000_000);
        }

        $this->info('Publishing domain events.');
        $lastPrune = 0;

        try {
            do {
                // After a lost connection the lock may be gone, and another
                // relay may hold it: then this one stops (review F7).
                try {
                    $leading = OutboxRelay::keepLeadership();
                } catch (Throwable $e) {
                    report($e);
                    usleep(2_000_000);

                    continue;
                }

                if (! $leading) {
                    $this->warn('Another relay took over publishing; stopping.');

                    return self::SUCCESS;
                }

                try {
                    $round = $relay->relayOnce();
                } catch (Throwable $e) {
                    // The database went away for a moment: report, wait, go on.
                    report($e);
                    $round = ['published' => 0, 'failed' => 0, 'dead' => 0];
                    usleep(2_000_000);
                }

                if ($round['failed'] > 0 || $round['dead'] > 0) {
                    $this->warn("Published {$round['published']}, {$round['failed']} to retry, {$round['dead']} set aside.");
                }

                if (time() - $lastPrune >= 60) {
                    $relay->prune();
                    $lastPrune = time();
                }

                if (! $once && $round['published'] === 0) {
                    usleep($idle);
                }
            } while (! $once && ! $expired());
        } finally {
            OutboxRelay::releaseLeadership();
        }

        return self::SUCCESS;
    }
}
