<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Promotions\OfferService;
use App\Application\Promotions\PromotionService;
use Illuminate\Console\Command;

final class ReconcilePromotions extends Command
{
    protected $signature = 'promotions:reconcile';

    protected $description = 'Activate promotions and restaurant offers that are due and expire those that have ended';

    public function handle(PromotionService $promotions, OfferService $offers): int
    {
        $result = $promotions->reconcileSchedules();
        $offerResult = $offers->reconcileSchedules();

        $this->info(sprintf(
            '%d activated, %d expired.',
            $result['activated'],
            $result['expired'],
        ));

        $this->info(sprintf('Offers: %d activated, %d expired.', $offerResult['activated'], $offerResult['expired']));

        return self::SUCCESS;
    }
}
