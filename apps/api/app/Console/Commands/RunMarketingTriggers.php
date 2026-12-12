<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Notifications\Campaigns;
use Illuminate\Console\Command;

/**
 * Automated campaigns (close-out: marketing and push): a bag left behind, a
 * first order, a customer gone quiet, a birthday. Every five minutes.
 */
final class RunMarketingTriggers extends Command
{
    protected $signature = 'marketing:triggers';

    protected $description = 'Send automated marketing messages that are due';

    public function handle(Campaigns $campaigns): int
    {
        $handled = $campaigns->runTriggers();

        if ($handled > 0) {
            $this->info("{$handled} automated message(s) handled.");
        }

        return self::SUCCESS;
    }
}
