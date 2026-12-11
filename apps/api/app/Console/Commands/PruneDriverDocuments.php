<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Drivers\DriverDocuments;
use Illuminate\Console\Command;

/**
 * Identity document files are deleted a set time after the review decision
 * (tracker G-71, config/retention.php, docs/ops/data-retention.md). Daily.
 */
final class PruneDriverDocuments extends Command
{
    protected $signature = 'drivers:prune-documents';

    protected $description = 'Delete driver identity document files past their retention period';

    public function handle(DriverDocuments $documents): int
    {
        foreach ($documents->prune() as $rule => $count) {
            if ($count > 0) {
                $this->info("{$count} document file(s) deleted ({$rule}).");
            }
        }

        return self::SUCCESS;
    }
}
