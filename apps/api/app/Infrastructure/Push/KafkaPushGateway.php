<?php

declare(strict_types=1);

namespace App\Infrastructure\Push;

use App\Domain\Providers\PushGateway;
use App\Infrastructure\Kafka\KafkaProducer;
use App\Support\Tracing\Trace;

/**
 * Puts notifications on the push.notifications topic for the Push
 * Notification Service. Keyed by person, so one person's notifications stay
 * in order. Carries the request id and traceparent as message headers.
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
            // The id of the request that caused it, so the Push Notification
            // Service's log lines can be tied back to it (audit G-73).
            'headers' => Trace::headers(),
        ]]);
    }

    public function name(): string
    {
        return 'kafka';
    }
}
