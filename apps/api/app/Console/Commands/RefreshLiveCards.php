<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Notifications\LiveActivities;
use Illuminate\Console\Command;

/**
 * Keeps the order cards on closed phones current between events
 * (docs/ops/live-updates.md): the iPhone Live Activity, the Android order
 * card and the home screen widgets. An order whose card would now read
 * differently - its window passed ("running late"), its estimate or driver
 * changed, an event was missed - is sent again.
 */
final class RefreshLiveCards extends Command
{
    protected $signature = 'orders:refresh-live-cards';

    protected $description = 'Send closed phones the order card again when what it shows changed without an event';

    public function handle(LiveActivities $cards): int
    {
        $sent = $cards->sweep();

        if ($sent > 0) {
            $this->info("{$sent} order card(s) brought up to date.");
        }

        return self::SUCCESS;
    }
}
