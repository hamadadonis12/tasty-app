<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Growth\PlusMembership;
use Illuminate\Console\Command;

/**
 * TastyLife Plus's timed work (docs/ops/tastylife-plus.md): payment
 * requests nobody approved lapse, members are reminded before their period
 * ends, paid memberships ask for the next payment, and memberships whose
 * time is up end.
 */
final class RunPlusMemberships extends Command
{
    protected $signature = 'plus:run';

    protected $description = 'Renew, remind and end TastyLife Plus memberships that are due';

    public function handle(PlusMembership $membership): int
    {
        $this->info(sprintf('%d memberships changed.', $membership->run()));

        return self::SUCCESS;
    }
}
