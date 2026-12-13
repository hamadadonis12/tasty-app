<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Dispatch\StrandedDeliveries;
use Illuminate\Console\Command;

/**
 * Ready orders with no driver, and deliveries that stopped moving, go to a
 * person (staging report R1, P3, bug 6). Every minute from the scheduler.
 */
final class EscalateStrandedDeliveries extends Command
{
    protected $signature = 'deliveries:escalate';

    protected $description = 'Escalate ready orders with no driver and stuck deliveries to operations; give back orders whose silent driver never collected the food';

    public function handle(StrandedDeliveries $stranded): int
    {
        $result = $stranded->watch();

        $this->info(sprintf(
            '%d with no driver, %d stuck escalated; %d given back to dispatch.',
            $result['no_driver'],
            $result['stuck'],
            $result['released'],
        ));

        return self::SUCCESS;
    }
}
