<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Growth\PointsExpiry;
use App\Application\Growth\RewardVouchers;
use Illuminate\Console\Command;

/**
 * Points past the expiry the points rules set, and free-delivery vouchers
 * past their date (docs/ops/tastylife-plus.md). Nothing expires while the
 * rule is "never", the default.
 */
final class ExpireLoyaltyPoints extends Command
{
    protected $signature = 'loyalty:expire-points';

    protected $description = 'Write off points and points vouchers that have run out';

    public function handle(PointsExpiry $points, RewardVouchers $vouchers): int
    {
        $this->info(sprintf('%d points expired, %d vouchers expired.', $points->expireDue(), $vouchers->expireDue()));

        return self::SUCCESS;
    }
}
