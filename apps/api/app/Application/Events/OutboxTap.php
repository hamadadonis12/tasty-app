<?php

declare(strict_types=1);

namespace App\Application\Events;

use App\Models\OutboxMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A second reader of the domain-event outbox, for partner webhooks (tracker
 * G-126).
 *
 * The Kafka relay moves rows from pending to published; this reader keeps its
 * own mark (webhooks_at), so the two never wait on each other. Rows are taken
 * oldest first and locked while they are handled, so two webhook workers
 * never take the same one. A row committed late - a long transaction with a
 * lower id - is still taken, on a later round: nothing is skipped.
 *
 * Without Kafka, nobody else reads the outbox, so a row this reader has
 * taken is also marked published - otherwise it would wait for a relay that
 * does not run, and the outbox health check would report a backlog that is
 * not there. Published rows are pruned by the relay's rules either way.
 */
final class OutboxTap
{
    /**
     * Hands the oldest waiting events to $handle, then marks them taken, all
     * in one transaction: if $handle fails, the events stay waiting.
     *
     * @param  callable(Collection<int, OutboxMessage>): void  $handle
     */
    public function take(int $limit, callable $handle): int
    {
        return DB::transaction(function () use ($limit, $handle): int {
            $rows = OutboxMessage::query()
                ->whereNull('webhooks_at')
                ->orderBy('id')
                ->limit($limit)
                ->lock('for update skip locked')
                ->get();

            if ($rows->isEmpty()) {
                return 0;
            }

            $handle($rows);

            $marks = ['webhooks_at' => now()];

            if (! self::kafkaConfigured()) {
                $marks += ['status' => OutboxMessage::PUBLISHED, 'published_at' => now()];
            }

            OutboxMessage::query()->whereKey($rows->modelKeys())->update($marks);

            return $rows->count();
        });
    }

    /**
     * How many events wait for the webhook worker, and how old the oldest is.
     *
     * @return array{waiting: int, oldest_seconds: int}
     */
    public static function backlog(): array
    {
        $oldest = OutboxMessage::query()->whereNull('webhooks_at')->min('created_at');

        return [
            'waiting' => OutboxMessage::query()->whereNull('webhooks_at')->count(),
            'oldest_seconds' => $oldest === null ? 0 : (int) max(0, Carbon::parse((string) $oldest)->diffInSeconds(now(), true)),
        ];
    }

    private static function kafkaConfigured(): bool
    {
        return (array) config('services.kafka.brokers', []) !== [];
    }
}
