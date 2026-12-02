<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Payments\PaymentService;
use Illuminate\Console\Command;

/**
 * Give up on payments the provider never answered for (audit NF-021).
 */
final class ExpireStuckPayments extends Command
{
    protected $signature = 'payments:expire-stuck';

    protected $description = 'Cancel payments left pending or processing past the time limit, so the customer can pay again';

    public function handle(PaymentService $payments): int
    {
        $count = $payments->expireStuck();

        if ($count > 0) {
            $this->info("{$count} stuck payment(s) cancelled.");
        }

        return self::SUCCESS;
    }
}
