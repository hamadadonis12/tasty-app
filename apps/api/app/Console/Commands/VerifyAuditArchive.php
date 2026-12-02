<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Check that no archived day of the audit trail was changed (audit G-70).
 *
 * Each day's file carries a signature made with the app's secret key. A file
 * edited after archiving - even with its .sha256 updated to match - fails.
 */
final class VerifyAuditArchive extends Command
{
    protected $signature = 'audit:verify';

    protected $description = 'Check the signature of every archived day of the audit trail';

    public function handle(): int
    {
        $disk = Storage::disk('audit_archive');
        $bad = [];
        $checked = 0;

        foreach ($disk->allFiles('audit') as $file) {
            if (! str_ends_with($file, '.jsonl')) {
                continue;
            }

            $checked++;
            $signature = $disk->exists("{$file}.sig") ? trim((string) $disk->get("{$file}.sig")) : '';

            if ($signature === '' || ! hash_equals(ArchiveAuditLog::signature((string) $disk->get($file)), $signature)) {
                $bad[] = $file;
            }
        }

        if ($bad !== []) {
            foreach ($bad as $file) {
                $this->error("Changed or unsigned: {$file}");
            }

            return self::FAILURE;
        }

        $this->info("{$checked} archived days checked; none changed.");

        return self::SUCCESS;
    }
}
