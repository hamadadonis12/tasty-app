<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Devices\PushResultHandler;
use App\Infrastructure\Kafka\KafkaConsumer;
use App\Support\Tracing\Trace;
use Illuminate\Console\Command;
use Throwable;

/**
 * Reads what the Push Notification Service reports for each phone, from the
 * push.results topic, and forgets tokens that no longer work.
 *
 * Runs as its own long-lived container (push-results in deploy/compose.yml).
 * Stops cleanly on SIGTERM, after the message in hand.
 */
final class ConsumePushResults extends Command
{
    protected $signature = 'push:results {--max-time=0 : Stop after this many seconds (0 = run until stopped)}';

    protected $description = 'Read push delivery results from Kafka and forget dead tokens';

    public function handle(PushResultHandler $handler): int
    {
        $brokers = (array) config('services.kafka.brokers', []);

        if ($brokers === []) {
            $this->error('KAFKA_BROKERS is not set.');

            return self::FAILURE;
        }

        $consumer = new KafkaConsumer(
            $brokers,
            (string) config('services.kafka.results_group'),
            (string) config('services.kafka.client_id'),
        );

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $consumer->stop());
            pcntl_signal(SIGINT, fn () => $consumer->stop());
        }

        $maxTime = (int) $this->option('max-time');
        $started = time();
        $topic = (string) config('services.kafka.results_topic');

        $this->info("Reading {$topic}.");

        $consumer->consume(
            $topic,
            function (string $key, string $value, array $headers = []) use ($handler): void {
                // Log lines about this result carry the id of the API request
                // that sent the notification (audit G-73).
                Trace::fromHeaders($headers);

                try {
                    $result = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    report(new \RuntimeException("Unreadable push result for device {$key}."));

                    return;
                }

                if (is_array($result)) {
                    $handler->handle($result);
                }

                Trace::end();
            },
            $maxTime > 0 ? fn (): bool => time() - $started >= $maxTime : null,
        );

        return self::SUCCESS;
    }
}
