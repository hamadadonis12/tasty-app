<?php

declare(strict_types=1);

namespace App\Infrastructure\Realtime;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * One realtime event, on its way to a WebSocket subscriber.
 *
 * Broadcast now rather than queued: the event bus already runs after the
 * database commit, and a queue in between would add a worker's latency to the
 * one thing a socket exists to make fast.
 */
final class RealtimeBroadcast implements ShouldBroadcastNow
{
    public function __construct(
        public readonly string $channel,
        public readonly string $type,
        public readonly array $payload,
    ) {}

    /**
     * Private, always. A public channel would let anybody who knew a branch's
     * id listen to its orders arriving.
     */
    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel($this->channel);
    }

    public function broadcastAs(): string
    {
        return $this->type;
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
