<?php

declare(strict_types=1);

namespace App\Infrastructure\Kafka;

use App\Domain\Providers\EventPublisher;
use App\Support\Resilience\Resilience;

/**
 * Domain events onto Kafka, through the same producer push notifications
 * use (idempotent, acknowledged by every in-sync replica).
 */
final class KafkaEventPublisher implements EventPublisher
{
    public function __construct(private readonly KafkaProducer $producer) {}

    public function publish(array $messages): array
    {
        // Only "Kafka could not be reached at all" counts towards the
        // breaker; one refused message (too large) is that message's problem.
        return app(Resilience::class)->guard('kafka', fn (): array => $this->producer->publish(array_map(
            fn (array $m): KafkaMessage => new KafkaMessage($m['topic'], $m['key'], $m['value'], $m['headers']),
            $messages,
        )));
    }

    public function name(): string
    {
        return 'kafka';
    }
}
