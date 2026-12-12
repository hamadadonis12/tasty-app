<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Restaurants\RestaurantKyc;
use Illuminate\Console\Command;

/**
 * Restaurant papers, once a day (close-out A5): owners reminded 30, 7 and 1
 * days before a document expires and when it has, each reminder once; then
 * files past their retention period deleted (config/retention.php).
 */
final class RestaurantDocumentsDaily extends Command
{
    protected $signature = 'restaurants:documents';

    protected $description = 'Remind restaurant owners of expiring papers and delete document files past their retention period';

    public function handle(RestaurantKyc $kyc): int
    {
        $sent = $kyc->remindExpiring();
        $this->info("{$sent['reminders']} reminder(s), {$sent['expired']} expiry notice(s) sent.");

        foreach ($kyc->prune() as $rule => $count) {
            if ($count > 0) {
                $this->info("{$count} document file(s) deleted ({$rule}).");
            }
        }

        return self::SUCCESS;
    }
}
