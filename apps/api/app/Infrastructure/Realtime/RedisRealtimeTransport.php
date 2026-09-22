<?php

declare(strict_types=1);

namespace App\Infrastructure\Realtime;

use App\Domain\Providers\RealtimeTransport;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Redis pub/sub.
 *
 * Failures are swallowed on purpose. The durable row in realtime_events has
 * already been written by the time this runs, so a Redis outage costs latency
 * - clients fall back to polling and see the same events a few seconds later -
 * and must not fail the request that produced the event. An order should not
 * fail to move to Ready because a notification could not be pushed.
 */
final class RedisRealtimeTransport implements RealtimeTransport
{
    public function publish(string $channel, string $type, array $payload): void
    {
        try {
            Redis::publish($channel, json_encode(['type' => $type, 'payload' => $payload]));
        } catch (Throwable) {
            // Deliberately ignored; see the class comment.
        }
    }

    public function isConfigured(): bool
    {
        try {
            Redis::connection()->ping();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function name(): string
    {
        return 'redis';
    }
}
