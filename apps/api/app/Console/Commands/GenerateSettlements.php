<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Settlements\SettlementGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Weekly settlement statements for every restaurant and driver (audit G-110).
 */
final class GenerateSettlements extends Command
{
    protected $signature = 'settlements:generate {--from= : Period start (date, city time)} {--to= : Period end (date, city time, exclusive)}';

    protected $description = 'Write settlement statements for the last complete week (or the given period) in every active city';

    public function handle(SettlementGenerator $generator): int
    {
        foreach (SettlementGenerator::activeCities() as $city) {
            $tz = (string) $city->getAttribute('timezone');

            [$start, $end] = $this->option('from') && $this->option('to')
                ? [CarbonImmutable::parse((string) $this->option('from'), $tz)->startOfDay()->utc(), CarbonImmutable::parse((string) $this->option('to'), $tz)->startOfDay()->utc()]
                : SettlementGenerator::lastWeek($city);

            $made = $generator->generate($city, $start, $end);
            $this->info(sprintf('%s: %d restaurant and %d driver statement(s).', $city->getAttribute('name'), $made['restaurants'], $made['drivers']));
        }

        return self::SUCCESS;
    }
}
