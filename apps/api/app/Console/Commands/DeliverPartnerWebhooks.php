<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Partners\WebhookFanout;
use App\Application\Partners\WebhookSender;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sends partner webhooks (tracker G-126): reads new domain events from the
 * outbox, writes a delivery per subscribed endpoint, and sends what is due,
 * retrying failures with growing waits.
 *
 * Runs as its own long-lived container (partner-webhooks in deploy/compose.yml),
 * and once a minute from the scheduler as a safety net. Several at once are
 * safe: each takes its events and deliveries with SKIP LOCKED.
 */
final class DeliverPartnerWebhooks extends Command
{
    protected $signature = 'partners:webhooks
        {--once : One round, then stop}
        {--max-time=0 : Stop after this many seconds (0: run until stopped)}';

    protected $description = 'Send partner webhooks from the domain-event outbox';

    private bool $stopping = false;

    public function handle(WebhookFanout $fanout, WebhookSender $sender): int
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stopping = true);
            pcntl_signal(SIGINT, fn () => $this->stopping = true);
        }

        $started = time();
        $maxTime = (int) $this->option('max-time');
        $once = (bool) $this->option('once');
        $lastPrune = 0;

        if (! (bool) config('partners.webhooks.enabled')) {
            $this->info('Partner webhooks are off (PARTNER_WEBHOOKS_ENABLED): nothing to send.');

            // As a service it stays up, idle, until stopped: exiting would
            // have Docker start it again and again, and a release wait on it.
            while (! $once && ! $this->stopping && ($maxTime === 0 || time() - $started < $maxTime)) {
                sleep(1);
            }

            return self::SUCCESS;
        }

        do {
            $busy = false;

            try {
                $read = $fanout->run();
                $round = $sender->sendDue();
                $busy = $read > 0 || $round['sent'] + $round['failed'] > 0;

                if ($round['failed'] > 0) {
                    $this->warn("Sent {$round['sent']}, {$round['failed']} to retry.");
                }

                if (time() - $lastPrune >= 3600) {
                    $sender->prune();
                    $lastPrune = time();
                }
            } catch (Throwable $e) {
                // The database went away for a moment: report, wait, go on.
                report($e);
                sleep(2);
            }

            if (! $once && ! $busy) {
                usleep(500_000);
            }
        } while (! $once && ! $this->stopping && ($maxTime === 0 || time() - $started < $maxTime));

        return self::SUCCESS;
    }
}
