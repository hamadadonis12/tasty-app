<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Models\OutboxMessage;
use Illuminate\Support\Collection;

/**
 * A port (docs/architecture/service-boundaries.md): another module that
 * turns the same outbox events into webhooks of its own - the POS
 * integration (Integrations\PosEventFanout).
 *
 * The partner fan-out hands each listener the events it read, inside the
 * same transaction (an error leaves the events waiting for both), after
 * leaving out those too old to send. tick() is called every round, with or
 * without events, for work that is not started by an event (a store that
 * opened at its hour).
 */
interface OutboxListener
{
    /** @param  Collection<int, OutboxMessage>  $rows */
    public function handle(Collection $rows): void;

    public function tick(): void;
}
