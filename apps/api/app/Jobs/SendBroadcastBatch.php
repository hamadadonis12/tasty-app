<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Notifications\Broadcasts;
use App\Domain\Providers\PushGateway;
use App\Models\Broadcast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One batch of a message to many people (tracker G-127, #51), then the next.
 *
 * Batches run one after another, never side by side for the same message,
 * with a pause between them (config broadcasts.pause_seconds): a message to
 * every customer reaches them over minutes instead of hitting the database
 * and the push service all at once. A failed batch is retried from where it
 * stopped; one that keeps failing marks the message failed in the history.
 */
final class SendBroadcastBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 120];

    public function __construct(public readonly int $broadcastId) {}

    public function handle(Broadcasts $broadcasts, PushGateway $gateway): void
    {
        $broadcast = Broadcast::query()->find($this->broadcastId);

        if ($broadcast === null) {
            return;
        }

        // Never two batches of one message at once. The lock is let go before
        // the next batch is queued, so a synchronous queue runs it too.
        $lock = Cache::lock('broadcast:'.$this->broadcastId, 300);
        if (! $lock->get()) {
            $this->release(10);

            return;
        }

        try {
            $more = $broadcasts->sendBatch($broadcast, $gateway);
        } finally {
            $lock->release();
        }

        if ($more) {
            self::dispatch($this->broadcastId)->delay(now()->addSeconds(max(0, (int) config('broadcasts.pause_seconds', 2))));
        }
    }

    public function failed(?Throwable $e): void
    {
        $broadcast = Broadcast::query()->find($this->broadcastId);

        if ($broadcast !== null) {
            app(Broadcasts::class)->failed($broadcast);
        }
    }
}
