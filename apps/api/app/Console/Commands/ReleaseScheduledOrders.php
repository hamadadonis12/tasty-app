<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Orders\OrderScheduling;
use Illuminate\Console\Command;

/**
 * Orders for later reach their restaurant on time (tracker G-124).
 *
 * Every minute: each scheduled order whose release time has come - its slot
 * minus the kitchen's preparation time (busy mode included) and the travel
 * estimate - becomes a placed order the restaurant sees and accepts as usual.
 * The slot is checked again first: a branch that has closed meanwhile, or a
 * release far too late, cancels the order with its own reason.
 */
final class ReleaseScheduledOrders extends Command
{
    protected $signature = 'orders:release-scheduled';

    protected $description = 'Send orders for later to their restaurant when their time comes';

    public function handle(OrderScheduling $scheduling): int
    {
        $result = $scheduling->releaseDue();

        if ($result['released'] + $result['cancelled'] > 0) {
            $this->info("{$result['released']} order(s) released, {$result['cancelled']} cancelled.");
        }

        return self::SUCCESS;
    }
}
