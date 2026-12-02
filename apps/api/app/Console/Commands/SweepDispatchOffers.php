<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Dispatch\OfferSweeper;
use Illuminate\Console\Command;

/**
 * Runs every minute in the scheduler; also useful by hand during a demo.
 */
final class SweepDispatchOffers extends Command
{
    protected $signature = 'dispatch:sweep';

    protected $description = 'Expire lapsed dispatch offers and re-dispatch their deliveries';

    public function handle(OfferSweeper $sweeper): int
    {
        $result = $sweeper->sweep();

        $this->info(sprintf(
            '%d offer(s) expired, %d delivery/deliveries re-dispatched.',
            $result['expired'],
            $result['redispatched'],
        ));

        return self::SUCCESS;
    }
}
