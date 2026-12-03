<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

use App\Domain\Providers\EventPublisher;

/** No KAFKA_BROKERS: there is nowhere to publish domain events. */
final class UnconfiguredEventPublisher implements EventPublisher
{
    public function publish(array $messages): array
    {
        throw new KafkaException('KAFKA_BROKERS is not set: domain events cannot be published.');
    }

    public function name(): string
    {
        return 'none';
    }
}
