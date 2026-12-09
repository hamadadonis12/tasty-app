<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Settlements\CashCatchUp;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * One-off: money from before the cash fixes (docs/ops/runbooks.md, "Cash
 * from before the cash fixes"). Dry run unless --apply.
 */
final class CatchUpCash extends Command
{
    protected $signature = 'settlements:cash-catch-up
        {--driver-cash-since= : Put driver cash collected since this date (UTC) on the ledger}
        {--correct-pickups : Correct cash pickups already paid out on statements}
        {--apply : Write the changes (without it, only report)}';

    protected $description = 'Backfill driver cash and correct cash pickups settled before the cash fixes';

    public function handle(CashCatchUp $catchUp): int
    {
        $apply = (bool) $this->option('apply');

        if ($this->option('driver-cash-since')) {
            $done = $catchUp->backfillDriverCash(CarbonImmutable::parse((string) $this->option('driver-cash-since'), 'UTC'), ! $apply);
            $this->info(sprintf('%s %d driver cash collection(s), %d in minor units.', $apply ? 'Recorded' : 'Would record', $done['orders'], $done['amount_minor']));
        }

        if ($this->option('correct-pickups')) {
            $done = $catchUp->correctCashPickups(! $apply);
            $this->info(sprintf('%s %d cash pickup correction(s), %d in minor units.', $apply ? 'Recorded' : 'Would record', $done['orders'], $done['amount_minor']));
        }

        if (! $this->option('driver-cash-since') && ! $this->option('correct-pickups')) {
            $this->warn('Nothing asked: give --driver-cash-since=DATE and/or --correct-pickups.');
        }

        return self::SUCCESS;
    }
}
