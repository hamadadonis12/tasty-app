<?php

declare(strict_types=1);

namespace App\Domain\Providers;

/**
 * Where the outbox relay hands domain events over: Kafka in production.
 */
interface EventPublisher
{
    /**
     * Writes the messages and reports which ones were not stored.
     *
     * @param  list<array{topic: string, key: string, value: string, headers: array<string, string>}>  $messages
     * @return array<int, string> the reason for each message, by position,
     *                            that was not stored; empty when all were
     *
     * @throws \RuntimeException when nothing could be sent at all
     */
    public function publish(array $messages): array;

    public function name(): string;
}
