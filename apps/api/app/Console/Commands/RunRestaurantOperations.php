<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Orders\AutoAcceptOrders;
use App\Application\Restaurants\BranchOperations;
use Illuminate\Console\Command;

/**
 * Every minute (restaurant ops, items 1-3):
 *
 * - busy modes, pauses and temporary closures that reached their end are
 *   written down once each as having ended by themselves (they already
 *   stopped counting at that moment; this puts it on the record and
 *   refreshes the customer lists);
 * - new orders at branches that accept automatically, which the first
 *   attempt missed, are accepted.
 */
final class RunRestaurantOperations extends Command
{
    protected $signature = 'restaurants:operations';

    protected $description = 'Record busy modes and closures that ended by themselves, and accept orders the automatic acceptance missed';

    public function handle(BranchOperations $operations, AutoAcceptOrders $autoAccept): int
    {
        $ended = $operations->recordExpiries();
        $accepted = $autoAccept->sweep();

        $this->info("Busy ended: {$ended['busy_ended']}, closures ended: {$ended['closures_ended']}, orders accepted: {$accepted}");

        return self::SUCCESS;
    }
}
