<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Events\OutboxRelay;
use Illuminate\Console\Command;

/**
 * Sends domain events that were set aside as dead again, once the cause is
 * fixed (a topic created, a broker back). See docs/ops/runbooks.md.
 */
final class RetryOutbox extends Command
{
    protected $signature = 'outbox:retry {event_id?* : Only these events (default: every dead one)}';

    protected $description = 'Queue dead domain events to be published again';

    public function handle(OutboxRelay $relay): int
    {
        /** @var list<string> $ids */
        $ids = array_values(array_map('strval', (array) $this->argument('event_id')));

        $count = $relay->retryDead($ids);
        $this->info("{$count} event(s) will be published again.");

        return self::SUCCESS;
    }
}
