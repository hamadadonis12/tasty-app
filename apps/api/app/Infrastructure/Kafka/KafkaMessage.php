<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

/**
 * One message to write: where, under which key, and with which headers.
 *
 * The key decides the partition, so messages with the same key are read in
 * the order they were written. Headers carry tracing (request id,
 * traceparent) without touching the body the schemas describe.
 */
final readonly class KafkaMessage
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $topic,
        public string $key,
        public string $value,
        public array $headers = [],
    ) {}
}
