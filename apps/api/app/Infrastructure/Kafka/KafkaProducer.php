<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

use FFI\CData;

/**
 * Writes messages to Kafka and waits until the cluster has them.
 *
 * Idempotent with acknowledgement from every in-sync replica, so a message
 * reported sent is stored, and a retry inside the library never duplicates
 * it. send() returns only when each message is confirmed, and throws if any
 * was refused or the cluster could not be reached in time; the queued job
 * that called it then retries.
 */
final class KafkaProducer
{
    private ?CData $client = null;

    private ?CData $queue = null;

    /** @var array<string, CData> */
    private array $topics = [];

    /**
     * @param  list<string>  $brokers
     */
    public function __construct(
        private readonly array $brokers,
        private readonly string $clientId = 'tastylife-api',
        private readonly int $timeoutMs = 15_000,
        private readonly ?string $libraryPath = null,
    ) {}

    /**
     * @param  list<array{key: string, value: string}>  $messages
     *
     * @throws KafkaException
     */
    public function send(string $topic, array $messages): void
    {
        if ($messages === []) {
            return;
        }

        $lib = Librdkafka::load($this->libraryPath);
        $client = $this->client($lib);
        $handle = $this->topics[$topic] ??= $lib->rd_kafka_topic_new($client, $topic, null)
            ?? throw new KafkaException("Kafka topic handle for {$topic} could not be created.");

        foreach ($messages as $message) {
            $deadline = microtime(true) + $this->timeoutMs / 1000;

            while ($lib->rd_kafka_produce(
                $handle,
                Librdkafka::PARTITION_UNASSIGNED,
                Librdkafka::MSG_F_COPY,
                $message['value'],
                strlen($message['value']),
                $message['key'],
                strlen($message['key']),
                null,
            ) === -1) {
                $error = $lib->rd_kafka_last_error();

                // The local buffer is full: let reports drain, then try again.
                if ($error !== Librdkafka::ERR_QUEUE_FULL || microtime(true) > $deadline) {
                    throw new KafkaException("Kafka refused a message for {$topic}: ".Librdkafka::error($lib, $error));
                }
                $this->drain($lib, 100);
            }
        }

        $this->awaitReports($lib, count($messages), $topic);
    }

    public function __destruct()
    {
        if ($this->client === null) {
            return;
        }

        $lib = Librdkafka::load($this->libraryPath);
        $lib->rd_kafka_flush($this->client, 2_000);

        if ($this->queue !== null) {
            $lib->rd_kafka_queue_destroy($this->queue);
        }
        foreach ($this->topics as $handle) {
            $lib->rd_kafka_topic_destroy($handle);
        }
        $lib->rd_kafka_destroy($this->client);
    }

    private function client(Librdkafka $lib): CData
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $conf = Librdkafka::conf($lib, [
            'bootstrap.servers' => implode(',', $this->brokers),
            'client.id' => $this->clientId,
            'acks' => 'all',
            'enable.idempotence' => 'true',
            // A message the cluster has not confirmed by then is reported failed.
            'message.timeout.ms' => (string) $this->timeoutMs,
            'socket.timeout.ms' => '10000',
            'linger.ms' => '5',
        ]);
        $lib->rd_kafka_conf_set_events($conf, Librdkafka::EVENT_DR | Librdkafka::EVENT_ERROR);

        $this->client = Librdkafka::client($lib, Librdkafka::PRODUCER, $conf);
        $this->queue = $lib->rd_kafka_queue_get_main($this->client);

        return $this->client;
    }

    /**
     * Waits for one delivery report per message just written.
     *
     * @throws KafkaException
     */
    private function awaitReports(Librdkafka $lib, int $expected, string $topic): void
    {
        $deadline = microtime(true) + ($this->timeoutMs + 5_000) / 1000;
        $confirmed = 0;
        $failures = [];

        while ($confirmed + count($failures) < $expected) {
            if (microtime(true) > $deadline) {
                throw new KafkaException("Kafka did not confirm messages for {$topic} in time.");
            }

            [$ok, $failed] = $this->drain($lib, 200);
            $confirmed += $ok;
            array_push($failures, ...$failed);
        }

        if ($failures !== []) {
            throw new KafkaException("Kafka did not store messages for {$topic}: ".implode('; ', array_unique($failures)));
        }
    }

    /**
     * Reads what is waiting on the client's event queue.
     *
     * @return array{0: int, 1: list<string>} confirmed count, failure reasons
     *
     * @throws KafkaException on a fatal client error
     */
    private function drain(Librdkafka $lib, int $timeoutMs): array
    {
        $ok = 0;
        $failed = [];

        $event = $lib->rd_kafka_queue_poll($this->queue, $timeoutMs);

        while ($event !== null) {
            $type = $lib->rd_kafka_event_type($event);

            if ($type === Librdkafka::EVENT_DR) {
                while (($message = $lib->rd_kafka_event_message_next($event)) !== null) {
                    $err = Librdkafka::read($message)['err'];
                    $err === 0 ? $ok++ : $failed[] = Librdkafka::error($lib, $err);
                }
            } elseif ($type === Librdkafka::EVENT_ERROR && $lib->rd_kafka_event_error_is_fatal($event) !== 0) {
                $reason = (string) $lib->rd_kafka_event_error_string($event);
                $lib->rd_kafka_event_destroy($event);

                throw new KafkaException("Kafka producer stopped: {$reason}");
            }
            // Passing errors (a broker briefly down) are retried by the library.

            $lib->rd_kafka_event_destroy($event);
            $event = $lib->rd_kafka_queue_poll($this->queue, 0);
        }

        return [$ok, $failed];
    }
}
