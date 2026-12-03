<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Settlements\Reconciliation;
use App\Application\Settlements\SettlementGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Yesterday's reconciliation for every city (audit G-123).
 */
final class RunDailyReconciliation extends Command
{
    protected $signature = 'reconciliation:daily {--date= : The day to check (city time); yesterday by default}';

    protected $description = 'Compare orders, recorded payments and settlements for a day and flag mismatches';

    public function handle(Reconciliation $reconciliation): int
    {
        foreach (SettlementGenerator::activeCities() as $city) {
            $tz = (string) $city->getAttribute('timezone');
            $date = $this->option('date')
                ? CarbonImmutable::parse((string) $this->option('date'), $tz)
                : CarbonImmutable::now($tz)->subDay();

            $report = $reconciliation->run($city, $date);
            $this->info(sprintf('%s %s: %d order(s), %d mismatch(es).', $city->getAttribute('name'), $date->format('Y-m-d'),
                $report->getAttribute('orders_checked'), $report->getAttribute('mismatch_count')));
        }

        return self::SUCCESS;
    }
}
