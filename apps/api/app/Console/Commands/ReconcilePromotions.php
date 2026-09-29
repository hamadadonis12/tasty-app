<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Promotions\PromotionService;
use Illuminate\Console\Command;

final class ReconcilePromotions extends Command
{
    protected $signature = 'promotions:reconcile';

    protected $description = 'Activate promotions that are due and expire those that have ended';

    public function handle(PromotionService $promotions): int
    {
        $result = $promotions->reconcileSchedules();

        $this->info(sprintf(
            '%d activated, %d expired.',
            $result['activated'],
            $result['expired'],
        ));

        return self::SUCCESS;
    }
}
