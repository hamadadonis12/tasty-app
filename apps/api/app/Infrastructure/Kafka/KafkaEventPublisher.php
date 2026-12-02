<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

use App\Domain\Providers\EventPublisher;

/**
 * Domain events onto Kafka, through the same producer push notifications
 * use (idempotent, acknowledged by every in-sync replica).
 */
final class KafkaEventPublisher implements EventPublisher
{
    public function __construct(private readonly KafkaProducer $producer) {}

    public function publish(array $messages): array
    {
        return $this->producer->publish(array_map(
            fn (array $m): KafkaMessage => new KafkaMessage($m['topic'], $m['key'], $m['value'], $m['headers']),
            $messages,
        ));
    }

    public function name(): string
    {
        return 'kafka';
    }
}
