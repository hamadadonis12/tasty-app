<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Devices\PushMonitor;
use App\Application\Notifications\Broadcasts;
use App\Domain\Providers\PushGateway;
use App\Models\Broadcast;
use DateTimeInterface;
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
 * and the push service all at once.
 *
 * Resumable (review M1). A batch always starts after the last person
 * reached (cursor_user_id), and waiting for another batch of the same
 * message never uses up the job's chances: it is retried until a deadline
 * rather than a number of tries, and only real errors count
 * ($maxExceptions). A worker killed mid-batch leaves its lock behind for at
 * most $timeout seconds (shorter than the queue's retry_after), after which
 * the retried job carries on where the batch stopped. A message that still
 * fails is marked failed in the history and can be resumed from there.
 *
 * Each chain of batches carries the message's generation (PR #60 review,
 * NF-165). Resuming starts the next one; a batch of an older chain - still
 * queued, or waiting out a backoff - stops when it sees a newer generation,
 * and its failure no longer marks the resumed message failed.
 */
final class SendBroadcastBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds one batch may run; the lock lasts as long. */
    public int $timeout = 60;

    /** Real errors (the push gateway down) before the message is marked failed. */
    public int $maxExceptions = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 120];

    /**
     * The chain this batch belongs to. A plain property with a default, so a
     * batch queued before generations existed reads as the first chain.
     */
    public int $generation = 0;

    public function __construct(public readonly int $broadcastId, int $generation = 0)
    {
        $this->generation = $generation;
    }

    /** Retried until then, however often it waits for a lock. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public static function lockName(int $broadcastId): string
    {
        return 'broadcast:'.$broadcastId;
    }

    public function handle(Broadcasts $broadcasts, PushGateway $gateway): void
    {
        $broadcast = Broadcast::query()->find($this->broadcastId);

        if ($broadcast === null) {
            return;
        }

        // Never two batches of one message at once. The lock is let go before
        // the next batch is queued, so a synchronous queue runs it too.
        $lock = Cache::lock(self::lockName($this->broadcastId), $this->timeout);
        if (! $lock->get()) {
            $this->release(10);

            return;
        }

        try {
            // Read again under the lock: another run may have moved the
            // cursor since, and a batch must never be sent twice.
            $broadcast->refresh();

            // Someone resumed the message since this chain began: the new
            // chain carries on, this one stops here.
            if ((int) $broadcast->getAttribute('generation') !== $this->generation) {
                return;
            }

            $more = $broadcasts->sendBatch($broadcast, $gateway);
        } finally {
            $lock->release();
        }

        if ($more) {
            self::dispatch($this->broadcastId, $this->generation)->delay(now()->addSeconds(max(0, (int) config('broadcasts.pause_seconds', 2))));
        }
    }

    public function failed(?Throwable $e): void
    {
        // Shown on the admin Push health page and alerted, not only here.
        if ($e !== null) {
            app(PushMonitor::class)->handoverFailed('message to many', $e);
        }

        $broadcast = Broadcast::query()->find($this->broadcastId);

        if ($broadcast !== null) {
            app(Broadcasts::class)->failed($broadcast, $this->generation);
        }
    }
}
