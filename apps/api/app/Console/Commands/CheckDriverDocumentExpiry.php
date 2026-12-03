<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Drivers\DocumentExpiry;
use Illuminate\Console\Command;

/**
 * Remind drivers before their documents expire, and take drivers off the
 * road when a required one has (audit G-121).
 */
final class CheckDriverDocumentExpiry extends Command
{
    protected $signature = 'drivers:document-expiry';

    protected $description = 'Send document expiry reminders and pause dispatch for drivers whose required documents have expired';

    public function handle(DocumentExpiry $expiry): int
    {
        $done = $expiry->run();

        $this->info("{$done['reminders']} reminder(s) sent, {$done['suspended']} driver(s) taken out of dispatch.");

        return self::SUCCESS;
    }
}
