<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Deliveries\DeliveryCalls;
use Illuminate\Console\Command;

/**
 * Close in-app calls nobody closed (docs/ops/in-app-calls.md): those that
 * rang out unanswered become "missed", those past the longest allowed are
 * ended, and leftover connection messages are deleted.
 */
final class ExpireCalls extends Command
{
    protected $signature = 'calls:expire';

    protected $description = 'Mark unanswered in-app calls as missed, end calls that ran too long, delete leftover connection messages';

    public function handle(DeliveryCalls $calls): int
    {
        $this->info($calls->expireStale().' call(s) closed.');

        return self::SUCCESS;
    }
}
