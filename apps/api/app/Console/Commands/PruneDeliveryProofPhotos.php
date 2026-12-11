<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Deliveries\DeliveryProofs;
use App\Application\Deliveries\FailedDeliveries;
use App\Models\Dispute;
use Illuminate\Console\Command;

/**
 * Proof-of-delivery photos, and photos of failed deliveries (G-45), are
 * deleted after the retention period
 * (feature #41, config/retention.php, docs/ops/data-retention.md).
 *
 * A photo of somebody's front door is personal data: kept while a question
 * about the delivery can still come up, then removed. An order with a
 * dispute still open keeps its photo until the dispute is closed. The list of
 * such orders is asked of the disputes table here, in the console, so the
 * Fulfilment code that deletes photos does not read Support's data.
 */
final class PruneDeliveryProofPhotos extends Command
{
    protected $signature = 'deliveries:prune-proof-photos';

    protected $description = 'Delete proof-of-delivery photos past their retention period';

    public function handle(DeliveryProofs $proofs, FailedDeliveries $failures): int
    {
        $keep = Dispute::query()
            ->whereIn('status', ['open', 'investigating'])
            ->pluck('order_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $removed = $proofs->prune($keep);

        if ($removed > 0) {
            $this->info("{$removed} proof-of-delivery photo(s) deleted.");
        }

        // Photos of failed deliveries, after the same period (G-45).
        $evidence = $failures->pruneEvidence($keep);
        if ($evidence > 0) {
            $this->info("{$evidence} failed-delivery photo(s) deleted.");
        }

        return self::SUCCESS;
    }
}
