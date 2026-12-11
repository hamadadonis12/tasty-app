<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Accounts\AdminAccessRequests;
use App\Application\Accounts\AdminNetwork;
use Illuminate\Console\Command;

/**
 * Admin console addresses whose end date has passed are marked ended, and
 * "Request access" links and requests nobody acted on in time stop
 * (docs/ops/admin-vpn.md). The address check already ignores an entry past
 * its end date at that very moment; this keeps the list and the audit trail
 * telling the same story. Every five minutes, from the scheduler.
 */
final class EndAdminNetworkAccess extends Command
{
    protected $signature = 'admin-network:expire';

    protected $description = 'End admin console addresses past their end date and stale access requests';

    public function handle(AdminNetwork $network, AdminAccessRequests $requests): int
    {
        $ended = $network->endExpired();
        $stale = $requests->expireStale();

        $this->info("Ended {$ended} address(es); {$stale} request(s) expired.");

        return self::SUCCESS;
    }
}
