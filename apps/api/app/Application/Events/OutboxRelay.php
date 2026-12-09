<?php

declare(strict_types=1);

namespace App\Application\Events;

use App\Domain\Providers\EventPublisher;
use App\Models\OutboxMessage;
use App\Support\Resilience\CircuitOpenException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves domain events from the outbox to Kafka (audits G-87, G-181).
 *
 * At least once: a row is marked published only after Kafka confirmed it, so
 * a crash in between publishes it again. Consumers recognise a repeat by the
 * event id.
 *
 * In order per key: each round takes at most one row per key - the oldest
 * still waiting - so a later event can never overtake an earlier one, even
 * when the earlier one failed and is waiting to be retried.
 *
 * Retries back off (2 s, 4 s, 8 s ... up to 5 minutes). A row that keeps
 * failing is set aside as dead after the configured number of tries, so it
 * cannot hold its key's later events back for ever; the runbook says how to
 * look at it and send it again (`php artisan outbox:retry`).
 *
 * One relay works at a time (a database advisory lock); a second one waits
 * as a standby. Running two side by side would break the per-key order.
 */
final class OutboxRelay
{
    /** pg advisory lock key: "outbox" as a number. */
    public const LOCK_KEY = 0x6F7574626F78;

    public function __construct(private readonly EventPublisher $publisher) {}

    /**
     * Publishes one round of waiting events. Only the session holding the
     * relay lock (claimLeadership) gets any rows.
     *
     * @return array{published: int, failed: int, dead: int}
     */
    public function relayOnce(?int $batchSize = null): array
    {
        $batchSize ??= (int) config('events.outbox.batch_size', 200);

        /*
         * The oldest waiting row of each key, if it is due. A key whose oldest
         * row is backing off is skipped as a whole: its later rows are not
         * "the oldest", so they are not picked up either.
         */
        $rows = OutboxMessage::query()
            ->from('outbox_messages as o')
            ->select('o.*')
            ->where('o.status', OutboxMessage::PENDING)
            ->where('o.available_at', '<=', now())
            /*
             * Only while this database session holds the relay lock, checked
             * in the same statement that picks the rows (PR #50 review 5).
             * A connection that dropped and was silently reopened between
             * the round's leadership check and this select is a new session
             * without the lock: it reads nothing, so it cannot publish a
             * batch the new leader is publishing too.
             */
            ->whereRaw(self::HOLDS_LOCK_SQL, self::lockParts())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('outbox_messages as p')
                ->where('p.status', OutboxMessage::PENDING)
                ->whereColumn('p.partition_key', 'o.partition_key')
                ->whereColumn('p.id', '<', 'o.id'))
            ->orderBy('o.id')
            ->limit($batchSize)
            ->get();

        if ($rows->isEmpty()) {
            return ['published' => 0, 'failed' => 0, 'dead' => 0];
        }

        $messages = $rows->map(fn (OutboxMessage $row): array => [
            'topic' => (string) $row->getAttribute('topic'),
            'key' => (string) $row->getAttribute('partition_key'),
            'value' => (string) json_encode($row->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'headers' => array_map('strval', $row->headers),
        ])->values()->all();

        try {
            $failures = $this->publisher->publish($messages);
        } catch (CircuitOpenException) {
            // Kafka failed just before and is not being called: nothing was
            // tried, so no row uses up one of its attempts (audit G-96).
            return ['published' => 0, 'failed' => 0, 'dead' => 0];
        } catch (Throwable $e) {
            // Nothing is known to have been stored: every row tries again.
            $failures = array_fill_keys(array_keys($messages), $e->getMessage());
        }

        $published = [];
        $failed = 0;
        $dead = 0;

        foreach ($rows->values() as $position => $row) {
            if (! array_key_exists($position, $failures)) {
                $published[] = $row->getKey();

                continue;
            }

            $this->markFailed($row, $failures[$position]) ? $dead++ : $failed++;
        }

        if ($published !== []) {
            OutboxMessage::query()->whereKey($published)->update([
                'status' => OutboxMessage::PUBLISHED,
                'published_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => null,
            ]);
        }

        return ['published' => count($published), 'failed' => $failed, 'dead' => $dead];
    }

    /**
     * Deletes published rows older than the retention period, a slice at a
     * time so it never holds a long lock.
     *
     * While partner webhooks are on, a row is kept until their reader has
     * taken it too (OutboxTap, webhooks_at): published to Kafka is not read
     * by everyone (NF-158). Old rows it has not taken are not sent to
     * partners, only marked (WebhookFanout), so none is kept for ever.
     */
    public function prune(int $limit = 5_000): int
    {
        $before = now()->subHours((int) config('events.outbox.keep_published_hours', 72));
        $webhooks = (bool) config('partners.webhooks.enabled') ? ' and webhooks_at is not null' : '';

        return DB::delete(
            "delete from outbox_messages where id in (
                select id from outbox_messages where status = ? and published_at < ?{$webhooks} order by published_at limit ?
            )",
            [OutboxMessage::PUBLISHED, $before, $limit],
        );
    }

    /**
     * Sends dead rows again: all of them, or the ones named.
     *
     * @param  list<string>  $eventIds
     */
    public function retryDead(array $eventIds = []): int
    {
        return OutboxMessage::query()
            ->where('status', OutboxMessage::DEAD)
            ->when($eventIds !== [], fn ($q) => $q->whereIn('event_id', $eventIds))
            ->update(['status' => OutboxMessage::PENDING, 'attempts' => 0, 'available_at' => now()]);
    }

    /**
     * What the monitoring reads: how much is waiting, how old the oldest is,
     * and how many were set aside.
     *
     * @return array{pending: int, oldest_pending_seconds: int, dead: int}
     */
    public static function backlog(): array
    {
        $pending = OutboxMessage::query()->where('status', OutboxMessage::PENDING);
        $oldest = (clone $pending)->min('created_at');

        return [
            'pending' => (clone $pending)->count(),
            'oldest_pending_seconds' => $oldest === null ? 0 : (int) max(0, Carbon::parse((string) $oldest)->diffInSeconds(now())),
            'dead' => OutboxMessage::query()->where('status', OutboxMessage::DEAD)->count(),
        ];
    }

    /**
     * Holds the relay lock on this database session, so only one relay
     * publishes at a time. Released when the session ends.
     */
    public static function claimLeadership(): bool
    {
        return (bool) DB::selectOne('select pg_try_advisory_lock(?) as ok', [self::LOCK_KEY])?->ok;
    }

    /**
     * Whether this database session still holds the relay lock, re-claimed
     * if it can be (review F7).
     *
     * The lock belongs to a database session. If the connection drops,
     * Laravel reconnects on a new session that does not hold it, and a
     * standby relay may have taken it meanwhile: carrying on would publish
     * from two relays at once, out of order and twice. So every round first
     * checks the lock is still this session's; if it is not and cannot be
     * taken back, the relay must stop.
     */
    public static function keepLeadership(): bool
    {
        $held = (bool) DB::selectOne('select '.self::HOLDS_LOCK_SQL.' as held', self::lockParts())?->held;

        return $held || self::claimLeadership();
    }

    /** True when this session holds the relay's advisory lock. */
    private const HOLDS_LOCK_SQL = "exists (select 1 from pg_locks where locktype = 'advisory' and granted and pid = pg_backend_pid()
        and classid = ?::oid and objid = ?::oid and objsubid = 1)";

    /** @return array{0: string, 1: string} the lock key as pg_locks shows a bigint key: high and low halves */
    private static function lockParts(): array
    {
        return [(string) (self::LOCK_KEY >> 32), (string) (self::LOCK_KEY & 0xFFFFFFFF)];
    }

    public static function releaseLeadership(): void
    {
        DB::select('select pg_advisory_unlock(?)', [self::LOCK_KEY]);
    }

    /** @return bool true when the row was set aside as dead */
    private function markFailed(OutboxMessage $row, string $reason): bool
    {
        $attempts = (int) $row->getAttribute('attempts') + 1;
        $dead = $attempts >= (int) config('events.outbox.max_attempts', 12);

        $wait = min(
            (int) config('events.outbox.retry_max_seconds', 300),
            (int) config('events.outbox.retry_base_seconds', 2) * (2 ** min($attempts - 1, 16)),
        );

        $row->forceFill([
            'attempts' => $attempts,
            'last_error' => mb_substr($reason, 0, 1000),
            'status' => $dead ? OutboxMessage::DEAD : OutboxMessage::PENDING,
            'available_at' => now()->addSeconds($wait),
        ])->save();

        if ($dead) {
            Log::error('A domain event could not be published and was set aside.', [
                'event_id' => $row->getAttribute('event_id'),
                'type' => $row->getAttribute('type'),
                'attempts' => $attempts,
                'error' => $reason,
            ]);
        }

        return $dead;
    }
}
