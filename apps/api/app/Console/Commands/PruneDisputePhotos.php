<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Disputes\DisputePhotos;
use Illuminate\Console\Command;

/**
 * Photos customers sent with a problem on an order are removed after the
 * retention period, counted from when the case closed (config/retention.php,
 * docs/ops/data-retention.md). Never while the case is open.
 */
final class PruneDisputePhotos extends Command
{
    protected $signature = 'disputes:prune-photos';

    protected $description = 'Delete photos sent with a problem report once the case has been closed for the retention period';

    public function handle(DisputePhotos $photos): int
    {
        $this->info($photos->prune().' photo(s) deleted.');

        return self::SUCCESS;
    }
}
