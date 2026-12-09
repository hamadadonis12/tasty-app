<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Follow-ups from the review of PR #50, on top of 2026_12_08_100000 (which
 * is already in main and is not edited):
 *
 * - review 4: a negative statement is carried forward to the party's next
 *   one, with the new status carried_forward;
 * - review 3: a driver statement may take cash held in francs and in
 *   dollars, so "deducted once" is per statement and currency.
 *
 * Safe on live tables: the rule is added NOT VALID and validated without
 * blocking writes, and the index is replaced concurrently. Safe to run again
 * after an interrupted run: a half-built index is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table settlement_statements drop constraint if exists settlement_statements_status_known');
        DB::statement("alter table settlement_statements add constraint settlement_statements_status_known check (status in ('issued', 'paid', 'carried_forward')) not valid");
        DB::statement('alter table settlement_statements validate constraint settlement_statements_status_known');

        self::dropIfInvalid('driver_cash_deducted_once_per_currency');
        DB::statement("create unique index concurrently if not exists driver_cash_deducted_once_per_currency on driver_cash_entries (settlement_statement_id, currency) where kind = 'deducted'");
        DB::statement('drop index concurrently if exists driver_cash_deducted_once');
    }

    public function down(): void
    {
        // The old rules cannot hold once the new ones were used: refuse
        // rather than leave a half-built index and no uniqueness guard.
        if (DB::table('settlement_statements')->where('status', 'carried_forward')->exists()) {
            throw new RuntimeException('Statements have been carried forward; the old status rule cannot be restored.');
        }
        if (DB::table('driver_cash_entries')->where('kind', 'deducted')->select('settlement_statement_id')->groupBy('settlement_statement_id')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('A statement has cash deducted in two currencies; one deduction per statement cannot be restored.');
        }

        self::dropIfInvalid('driver_cash_deducted_once');
        DB::statement("create unique index concurrently if not exists driver_cash_deducted_once on driver_cash_entries (settlement_statement_id) where kind = 'deducted'");
        DB::statement('drop index concurrently if exists driver_cash_deducted_once_per_currency');

        DB::statement('alter table settlement_statements drop constraint if exists settlement_statements_status_known');
        DB::statement("alter table settlement_statements add constraint settlement_statements_status_known check (status in ('issued', 'paid')) not valid");
        DB::statement('alter table settlement_statements validate constraint settlement_statements_status_known');
    }

    /**
     * A concurrent build that failed (or was interrupted) leaves an INVALID
     * index behind, which "if not exists" would then take as done.
     */
    private static function dropIfInvalid(string $index): void
    {
        $invalid = DB::selectOne(
            'select 1 as present from pg_index i join pg_class c on c.oid = i.indexrelid where c.relname = ? and not i.indisvalid',
            [$index],
        );

        if ($invalid !== null) {
            DB::statement("drop index concurrently if exists {$index}");
        }
    }
};
