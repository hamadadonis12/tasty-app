<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Dispatch\DispatchPressure;
use Illuminate\Console\Command;

/**
 * Records, per city, orders waiting for a driver and drivers online, for the
 * busy-time delivery fee (tracker G-124, #59). Scheduled every minute.
 */
final class MeasureDispatchDemand extends Command
{
    protected $signature = 'dispatch:measure-demand';

    protected $description = 'Measure orders waiting for a driver and drivers online, per city, for busy-time pricing';

    public function handle(DispatchPressure $pressure): int
    {
        foreach ($pressure->measure() as $cityId => $reading) {
            $this->line("city {$cityId}: {$reading['waiting']} waiting, {$reading['online']} online");
        }

        return self::SUCCESS;
    }
}
