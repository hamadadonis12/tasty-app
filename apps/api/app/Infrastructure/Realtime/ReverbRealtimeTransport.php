<?php

declare(strict_types=1);

namespace App\Infrastructure\Realtime;

use App\Domain\Providers\RealtimeTransport;

/**
 * Pushing realtime events to WebSocket clients through Laravel Reverb.
 *
 * The events were already written to realtime_events and published to Redis,
 * but nothing listened on Redis, so the push reached nobody and every client
 * polled. This sends the same event over a private channel named after its
 * audience - "branch.7", "driver.3" - which a client may subscribe to only if
 * RealtimeAudiences says it may hear that audience.
 *
 * Polling stays. A socket is a latency optimisation, never the source of
 * truth: a client that loses its connection catches up from the feed, and a
 * failed push here costs latency, not correctness.
 */
final class ReverbRealtimeTransport implements RealtimeTransport
{
    public function publish(string $channel, string $type, array $payload): void
    {
        broadcast(new RealtimeBroadcast($channel, $type, $payload));
    }

    public function isConfigured(): bool
    {
        return config('broadcasting.default') === 'reverb'
            && filled(config('broadcasting.connections.reverb.key'));
    }

    public function name(): string
    {
        return 'reverb';
    }
}
