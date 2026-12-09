<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Remove personal data from old audit entries (audit NF-051).
 *
 * The entry stays - who did what, to what, when and why - but after
 * config('audit.personal_data_days') (90 by default, never under 30) its IP
 * address is emptied and the email, phone and name keys are removed from its
 * details. The database allows exactly that change and nothing else, and
 * only while this command has announced itself for its own transaction (see
 * the 2026_12_03_330000 migration), so the audit trail's protection holds.
 *
 * The archive never receives these fields in the first place
 * (ArchiveAuditLog), so nothing personal outlives this period there either.
 */
final class AnonymiseAuditLog extends Command
{
    /** The keys removed from before/after. Fixed in the database trigger too. */
    public const PERSONAL_KEYS = ['email', 'phone', 'first_name', 'last_name'];

    protected $signature = 'audit:anonymise';

    protected $description = 'Remove IP addresses and personal details from audit entries older than the configured period';

    public function handle(): int
    {
        $days = max(30, (int) config('audit.personal_data_days', 90));
        $cutoff = now()->subDays($days);
        $keys = 'array['.implode(', ', array_map(fn (string $k): string => "'{$k}'", self::PERSONAL_KEYS)).']';
        $total = 0;

        // In batches, each in its own short transaction, so a large first run
        // neither holds a long lock nor times out.
        do {
            $changed = DB::transaction(function () use ($days, $cutoff, $keys): int {
                DB::select("select set_config('tastylife.audit_anonymise', 'on', true)");
                DB::select("select set_config('tastylife.audit_personal_data_days', ?, true)", [(string) $days]);

                return DB::update("
                    update audit_logs
                       set ip_address = null,
                           before = before - {$keys},
                           after = after - {$keys}
                     where id in (
                         select id from audit_logs
                          where created_at < ?
                            and (ip_address is not null
                                 or jsonb_exists_any(before, {$keys})
                                 or jsonb_exists_any(after, {$keys}))
                          order by id
                          limit 1000)
                ", [$cutoff]);
            });

            $total += $changed;
        } while ($changed === 1000);

        $this->info("{$total} audit entries older than {$days} days had their personal data removed.");

        return self::SUCCESS;
    }
}
