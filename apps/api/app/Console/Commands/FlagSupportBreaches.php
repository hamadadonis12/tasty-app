<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Support\SupportCases;
use Illuminate\Console\Command;

/**
 * Mark support cases that missed their response or resolution target
 * (audit G-129).
 */
final class FlagSupportBreaches extends Command
{
    protected $signature = 'support:flag-breaches';

    protected $description = 'Flag support cases past their response or resolution time';

    public function handle(SupportCases $cases): int
    {
        $flagged = $cases->flagBreaches();

        if ($flagged['response'] + $flagged['resolution'] > 0) {
            $this->info("{$flagged['response']} response and {$flagged['resolution']} resolution breach(es) flagged.");
        }

        return self::SUCCESS;
    }
}
