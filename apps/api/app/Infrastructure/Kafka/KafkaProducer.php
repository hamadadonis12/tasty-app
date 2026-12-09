<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

use FFI\CData;

/**
 * Writes messages to Kafka and waits until the cluster has them.
 *
 * Idempotent with acknowledgement from every in-sync replica, so a message
 * reported sent is stored, and a retry inside the library never duplicates
 * it. Messages sharing a key keep their order (the library never reorders
 * within a partition when idempotence is on).
 *
 * publish() reports per message which were stored and which were not, so the
 * outbox relay can retry exactly the ones that failed. send() is the
 * all-or-nothing form the push job uses: it throws if any message was refused
 * or the cluster could not be reached in time, and the queued job retries.
 */
final class KafkaProducer
{
    private ?CData $client = null;

    private ?CData $queue = null;

    /**
     * The numbers carried with messages still waiting for a report, by
     * number. Kept here rather than per call, so a report that arrives after
     * a call gave up waiting never reads freed memory.
     *
     * @var array<int, CData>
     */
    private array $cells = [];

    private int $sequence = 0;

    /** @var array<int, int> message number => position in the current call */
    private array $positions = [];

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
     * @param  list<array{key: string, value: string, headers?: array<string, string>}>  $messages
     *
     * @throws KafkaException
     */
    public function send(string $topic, array $messages): void
    {
        $failures = $this->publish(array_map(
            fn (array $m): KafkaMessage => new KafkaMessage($topic, $m['key'], $m['value'], $m['headers'] ?? []),
            $messages,
        ));

        if ($failures !== []) {
            throw new KafkaException("Kafka did not store messages for {$topic}: ".implode('; ', array_unique($failures)));
        }
    }

    /**
     * Writes the messages and waits for the cluster's answer on each.
     *
     * @param  list<KafkaMessage>  $messages
     * @return array<int, string> the reason for each message (by position)
     *                            that was not stored; empty when all were
     *
     * @throws KafkaException when the client cannot be created or stops
     */
    public function publish(array $messages): array
    {
        if ($messages === []) {
            return [];
        }

        $lib = Librdkafka::load($this->libraryPath);
        $client = $this->client($lib);

        $failures = [];
        $waiting = 0;
        $this->positions = [];

        foreach ($messages as $index => $message) {
            $deadline = microtime(true) + $this->timeoutMs / 1000;
            $number = ++$this->sequence;
            $cell = $lib->opaque($number);

            while (true) {
                [$error, $reason] = $lib->produce($client, $message->topic, $message->key, $message->value, $message->headers, $cell);

                if ($error === 0) {
                    $this->cells[$number] = $cell;
                    $this->positions[$number] = $index;
                    $waiting++;
                    break;
                }

                // The local buffer is full: let reports drain, then try again.
                if ($error !== Librdkafka::ERR_QUEUE_FULL || microtime(true) > $deadline) {
                    Librdkafka::freeOpaque($cell);
                    $failures[$index] = "Kafka refused a message for {$message->topic}: {$reason}";
                    break;
                }

                $waiting -= $this->collect($lib, 100, $failures);
            }
        }

        $this->awaitReports($lib, $waiting, $failures);

        ksort($failures);

        return $failures;
    }

    public function __destruct()
    {
        if ($this->client === null) {
            return;
        }

        $lib = Librdkafka::load($this->libraryPath);
        $lib->rd_kafka_flush($this->client, 2_000);

        foreach ($this->cells as $cell) {
            Librdkafka::freeOpaque($cell);
        }

        if ($this->queue !== null) {
            $lib->rd_kafka_queue_destroy($this->queue);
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
     * Waits for one delivery report per message queued. A message the
     * cluster never answered for is a failure too: the caller retries it.
     *
     * @param  array<int, string>  $failures
     *
     * @throws KafkaException
     */
    private function awaitReports(Librdkafka $lib, int $expected, array &$failures): void
    {
        $deadline = microtime(true) + ($this->timeoutMs + 5_000) / 1000;
        $reported = 0;

        while ($reported < $expected) {
            if (microtime(true) > $deadline) {
                throw new KafkaException('Kafka did not confirm messages in time.');
            }

            $reported += $this->collect($lib, 200, $failures);
        }
    }

    /**
     * Reads what is waiting on the client's event queue.
     *
     * @param  array<int, string>  $failures  filled in by message position
     * @return int how many reports for this call's messages were read
     *
     * @throws KafkaException on a fatal client error
     */
    private function collect(Librdkafka $lib, int $timeoutMs, array &$failures): int
    {
        $count = 0;
        $event = $lib->rd_kafka_queue_poll($this->queue, $timeoutMs);

        while ($event !== null) {
            $type = $lib->rd_kafka_event_type($event);

            if ($type === Librdkafka::EVENT_DR) {
                while (($message = $lib->rd_kafka_event_message_next($event)) !== null) {
                    $number = $lib->opaqueOf($message);
                    $err = Librdkafka::read($message)['err'];

                    if (isset($this->cells[$number])) {
                        Librdkafka::freeOpaque($this->cells[$number]);
                        unset($this->cells[$number]);
                    }

                    // A late report for a call that already gave up is
                    // dropped: that call told its caller to retry.
                    if (! isset($this->positions[$number])) {
                        continue;
                    }

                    $index = $this->positions[$number];
                    unset($this->positions[$number]);
                    $count++;

                    if ($err !== 0) {
                        $failures[$index] = Librdkafka::error($lib, $err);
                    }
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

        return $count;
    }
}
