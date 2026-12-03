<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

use Closure;

/**
 * Reads a topic as a member of a consumer group.
 *
 * Offsets are committed only after the handler returns, one message at a
 * time: a crash mid-message reads it again (at least once), so handlers must
 * be safe to run twice.
 */
final class KafkaConsumer
{
    private bool $stopping = false;

    /**
     * @param  list<string>  $brokers
     */
    public function __construct(
        private readonly array $brokers,
        private readonly string $groupId,
        private readonly string $clientId = 'tastylife-api',
        private readonly ?string $libraryPath = null,
    ) {}

    /**
     * Calls $handle(string $key, string $value, array $headers) for each
     * message until stop() or until $until returns true (checked about once a
     * second).
     *
     * @param  Closure(string, string, array<string, string>): void  $handle
     * @param  (Closure(): bool)|null  $until
     *
     * @throws KafkaException
     */
    public function consume(string $topic, Closure $handle, ?Closure $until = null): void
    {
        $lib = Librdkafka::load($this->libraryPath);

        $conf = Librdkafka::conf($lib, [
            'bootstrap.servers' => implode(',', $this->brokers),
            'client.id' => $this->clientId,
            'group.id' => $this->groupId,
            'enable.auto.commit' => 'false',
            'auto.offset.reset' => 'earliest',
        ]);
        $client = Librdkafka::client($lib, Librdkafka::CONSUMER, $conf);
        $lib->rd_kafka_poll_set_consumer($client);

        $topics = $lib->rd_kafka_topic_partition_list_new(1);
        $lib->rd_kafka_topic_partition_list_add($topics, $topic, Librdkafka::PARTITION_UNASSIGNED);
        $error = $lib->rd_kafka_subscribe($client, $topics);
        $lib->rd_kafka_topic_partition_list_destroy($topics);

        try {
            if ($error !== 0) {
                throw new KafkaException("Could not subscribe to {$topic}: ".Librdkafka::error($lib, $error));
            }

            while (! $this->stopping && ($until === null || ! $until())) {
                $message = $lib->rd_kafka_consumer_poll($client, 1_000);

                if ($message === null) {
                    continue;
                }

                try {
                    $read = Librdkafka::read($message);

                    if ($read['err'] === 0) {
                        $handle($read['key'], $read['value'], $lib->headers($message));
                        $lib->rd_kafka_commit_message($client, $message, 0);
                    } elseif ($read['err'] !== Librdkafka::ERR_PARTITION_EOF) {
                        // Reported, not fatal: the library reconnects by itself.
                        report(new KafkaException('Kafka consumer: '.Librdkafka::error($lib, $read['err'])));
                    }
                } finally {
                    $lib->rd_kafka_message_destroy($message);
                }
            }
        } finally {
            $lib->rd_kafka_consumer_close($client);
            $lib->rd_kafka_destroy($client);
        }
    }

    public function stop(): void
    {
        $this->stopping = true;
    }
}
