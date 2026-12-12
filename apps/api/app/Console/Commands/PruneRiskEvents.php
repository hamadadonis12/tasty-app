<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Risk\RiskEvents;
use Illuminate\Console\Command;

/**
 * Remove what the trust and safety rules counted once it is older than
 * config('risk.keep_events_days') (enterprise gaps B4): the counting log and
 * the app integrity verdicts. Rules may count at most 90 days back, and rows
 * are kept 95 by default, so nothing a rule still counts is removed.
 */
final class PruneRiskEvents extends Command
{
    protected $signature = 'risk:prune';

    protected $description = 'Delete trust and safety counts and integrity checks past the time they are kept';

    public function handle(RiskEvents $events): int
    {
        $this->info($events->prune(max(1, (int) config('risk.keep_events_days', 95))).' old row(s) removed.');

        return self::SUCCESS;
    }
}
