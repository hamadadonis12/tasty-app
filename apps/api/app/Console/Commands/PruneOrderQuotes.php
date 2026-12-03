<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Customers\QuoteBook;
use Illuminate\Console\Command;

/**
 * Remove checkout quotes nobody used (audit G-119). They are working data,
 * kept a day after expiry for support questions and then deleted.
 */
final class PruneOrderQuotes extends Command
{
    protected $signature = 'orders:prune-quotes';

    protected $description = 'Delete unused checkout price quotes a day after they expired';

    public function handle(QuoteBook $quotes): int
    {
        $this->info($quotes->prune().' expired quote(s) removed.');

        return self::SUCCESS;
    }
}
