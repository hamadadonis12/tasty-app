<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Privacy\Consents;
use Illuminate\Console\Command;

/**
 * Consent records of accounts marked deleted are erased (close-out A6).
 * The customer's own deletion erases them at once; this catches every other
 * path. Daily.
 */
final class SweepConsents extends Command
{
    protected $signature = 'privacy:sweep-consents';

    protected $description = 'Erase the consent records of deleted accounts';

    public function handle(Consents $consents): int
    {
        $this->info($consents->sweepDeleted().' consent record(s) erased.');

        return self::SUCCESS;
    }
}
