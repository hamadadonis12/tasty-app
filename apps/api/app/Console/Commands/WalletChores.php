<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Wallet\WalletLedger;
use App\Application\Wallet\WalletTransfers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The wallet's routine work (docs/ops/wallet.md): closes transfers nobody
 * confirmed in time, and checks that every cached balance still equals the
 * sum of its ledger lines and every movement adds up to zero. A mismatch is
 * logged as critical: it must never happen, and a person must look.
 */
final class WalletChores extends Command
{
    protected $signature = 'wallet:chores';

    protected $description = 'Expire unconfirmed wallet transfers and check the wallet ledger adds up';

    public function handle(WalletTransfers $transfers, WalletLedger $ledger): int
    {
        $expired = $transfers->expireStale();
        if ($expired > 0) {
            $this->info("{$expired} unconfirmed transfer(s) expired.");
        }

        $problems = $ledger->check();
        foreach ($problems as $problem) {
            Log::critical('The wallet ledger does not add up.', ['problem' => $problem]);
            $this->error($problem);
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
