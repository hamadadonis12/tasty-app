<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Disputes\DisputePhotos;
use Illuminate\Console\Command;

/**
 * Photos customers added to problem reports (plan S2) are deleted once the
 * report has been closed for the retention period (config/retention.php,
 * docs/ops/data-retention.md). A photo of someone's meal, table or doorway
 * is personal data: kept while the report can still be asked about, never
 * while it is open.
 */
final class PruneDisputePhotos extends Command
{
    protected $signature = 'disputes:prune-photos';

    protected $description = 'Delete photos on problem reports closed longer than the retention period';

    public function handle(DisputePhotos $photos): int
    {
        $removed = $photos->prune();

        if ($removed > 0) {
            $this->info("{$removed} problem-report photo(s) deleted.");
        }

        return self::SUCCESS;
    }
}
