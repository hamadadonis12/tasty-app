<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Delete audit rows past the retention period - only those whose day is in
 * the archive. A day that was never archived is kept, whatever its age,
 * and reported.
 */
final class PruneAuditLog extends Command
{
    protected $signature = 'audit:prune';

    protected $description = 'Delete archived audit_logs rows older than the retention period';

    public function handle(): int
    {
        $days = (int) config('audit.retention_days');
        $cutoff = now('UTC')->subDays($days)->startOfDay();
        $disk = Storage::disk('audit_archive');

        $oldest = DB::table('audit_logs')->where('created_at', '<', $cutoff)->min('created_at');

        if ($oldest === null) {
            $this->info('Nothing past the retention period.');

            return self::SUCCESS;
        }

        $deleted = 0;

        for ($day = Carbon::parse($oldest, 'UTC')->startOfDay(); $day->lt($cutoff); $day->addDay()) {
            if (! $disk->exists(ArchiveAuditLog::pathFor($day))) {
                $this->warn("Kept {$day->toDateString()}: not archived yet.");

                continue;
            }

            $deleted += DB::transaction(function () use ($day, $days): int {
                // Scoped to this transaction; the trigger checks both.
                DB::select("select set_config('tastylife.audit_prune', 'on', true)");
                DB::select("select set_config('tastylife.audit_retention_days', ?, true)", [(string) $days]);

                return DB::table('audit_logs')
                    ->where('created_at', '>=', $day)
                    ->where('created_at', '<', $day->copy()->addDay())
                    ->delete();
            });
        }

        $this->info("{$deleted} audit entries older than {$days} days deleted.");

        return self::SUCCESS;
    }
}
