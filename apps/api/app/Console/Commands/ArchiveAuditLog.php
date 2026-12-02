<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Copy one day of the audit trail to the archive store.
 *
 * One JSON-lines file per UTC day, with a SHA-256 alongside, written once
 * and never overwritten. Point the `audit_archive` disk at storage this
 * database's credentials cannot touch - a bucket in another account, with
 * object lock - and the trail survives even someone who can drop triggers.
 */
final class ArchiveAuditLog extends Command
{
    protected $signature = 'audit:archive {--date= : The UTC day to archive (default: yesterday)}';

    protected $description = 'Copy a day of audit_logs to the separate archive store';

    public function handle(): int
    {
        $day = $this->option('date')
            ? Carbon::parse((string) $this->option('date'), 'UTC')->startOfDay()
            : now('UTC')->subDay()->startOfDay();

        $disk = Storage::disk('audit_archive');
        $path = self::pathFor($day);

        if ($disk->exists($path)) {
            $this->info("Already archived: {$path}");

            return self::SUCCESS;
        }

        if ($day->copy()->endOfDay()->isFuture()) {
            $this->error('That day is not over yet.');

            return self::FAILURE;
        }

        $lines = [];
        AuditLog::where('created_at', '>=', $day)
            ->where('created_at', '<', $day->copy()->addDay())
            ->orderBy('id')
            ->chunk(1000, function ($rows) use (&$lines): void {
                foreach ($rows as $row) {
                    $lines[] = json_encode(self::withoutPersonalData(
                        $row->getAttributes() + ['before' => $row->before, 'after' => $row->after],
                    ), JSON_UNESCAPED_UNICODE);
                }
            });

        $body = $lines === [] ? '' : implode("\n", $lines)."\n";

        $disk->put($path, $body);
        $disk->put("{$path}.sha256", hash('sha256', $body).'  '.basename($path)."\n");
        // Signed with the app's secret key, which is not stored with the
        // archive (audit G-70): editing the file and its .sha256 together no
        // longer goes unnoticed. `php artisan audit:verify` checks every day.
        $disk->put("{$path}.sig", self::signature($body)."\n");

        $this->info(count($lines)." entries archived to {$path}");

        return self::SUCCESS;
    }

    /**
     * The archive is kept for years and cannot be edited, so it never
     * receives personal data (audit NF-051). The IP address becomes a keyed
     * fingerprint - the same address still matches itself across entries,
     * but cannot be read back without the app's key - and the email, phone
     * and name keys are left out of the details. The database row keeps them
     * until audit:anonymise removes them.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function withoutPersonalData(array $entry): array
    {
        $ip = $entry['ip_address'] ?? null;
        unset($entry['ip_address']);
        $entry['ip_fingerprint'] = is_string($ip) && $ip !== ''
            ? substr(hash_hmac('sha256', $ip, 'audit-ip|'.(string) config('app.key')), 0, 16)
            : null;

        $personal = array_flip(AnonymiseAuditLog::PERSONAL_KEYS);

        foreach (['before', 'after'] as $side) {
            $value = $entry[$side] ?? null;

            // The stored JSON text, as the archive has always held it.
            if (is_string($value) && is_array($decoded = json_decode($value, true))) {
                $entry[$side] = json_encode(array_diff_key($decoded, $personal), JSON_UNESCAPED_UNICODE);
            } elseif (is_array($value)) {
                $entry[$side] = array_diff_key($value, $personal);
            }
        }

        return $entry;
    }

    public static function pathFor(Carbon $day): string
    {
        return 'audit/'.$day->format('Y/m/d').'.jsonl';
    }

    public static function signature(string $body): string
    {
        return hash_hmac('sha256', $body, 'audit-archive|'.(string) config('app.key'));
    }
}
