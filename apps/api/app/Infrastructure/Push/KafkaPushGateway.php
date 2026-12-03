<?php

declare(strict_types=1);

namespace App\Infrastructure\Push;

use App\Domain\Providers\PushGateway;
use App\Infrastructure\Kafka\KafkaProducer;

/**
 * Puts notifications on the push.notifications topic for the Push
 * Notification Service. Keyed by person, so one person's notifications stay
 * in order.
 */
final class KafkaPushGateway implements PushGateway
{
    public function __construct(
        private readonly KafkaProducer $producer,
        private readonly string $topic,
    ) {}

    public function publish(string $key, array $notification): void
    {
        $this->producer->send($this->topic, [[
            'key' => $key,
            'value' => (string) json_encode($notification, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]);
    }

    public function name(): string
    {
        return 'kafka';
    }
}
