<?php

declare(strict_types=1);

namespace App\Domain\Providers;

/**
 * Pushes an event to connected clients.
 *
 * The durable record is always written to realtime_events regardless of what
 * a transport does, so the polling fallback is complete on its own and a
 * transport failure degrades latency rather than losing the event.
 */
interface RealtimeTransport
{
    public function publish(string $channel, string $type, array $payload): void;

    public function isConfigured(): bool;

    public function name(): string;
}
