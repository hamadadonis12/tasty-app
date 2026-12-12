<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Notifications\Campaigns;
use Illuminate\Console\Command;

/**
 * Starts the campaign sendings that are due and releases messages whose
 * quiet hours are over (close-out: marketing and push). Every minute.
 */
final class RunMarketingClock extends Command
{
    protected $signature = 'marketing:tick';

    protected $description = 'Start due marketing campaign sendings and release messages held by quiet hours';

    public function handle(Campaigns $campaigns): int
    {
        $done = $campaigns->tick();

        if ($done['runs'] + $done['released'] > 0) {
            $this->info("{$done['runs']} sending(s) started, {$done['released']} held-back message(s) sent.");
        }

        return self::SUCCESS;
    }
}
