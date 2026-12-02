<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * One address, however it is capitalised.
 *
 * The unique indexes compared emails exactly, so Didier@BurgerLab.test and
 * didier@burgerlab.test could be two accounts - and a person who typed their
 * address with a capital at sign-in was told it did not exist. Addresses are
 * stored lowercase from now on, and uniqueness is enforced on lower(email) so
 * that holds even for a row written by something that skipped the model.
 *
 * If two rows already differ only by case this refuses, naming the address,
 * rather than picking one of two people's accounts to break.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'customers'] as $table) {
            $clash = DB::table($table)
                ->whereNotNull('email')
                ->selectRaw('lower(email) as address, count(*) as total')
                ->groupByRaw('lower(email)')
                ->havingRaw('count(*) > 1')
                ->first();

            if ($clash !== null) {
                throw new RuntimeException(
                    "{$table} has {$clash->total} accounts for {$clash->address} differing only in capitalisation. "
                    .'Merge or rename them by hand, then run this migration again.'
                );
            }

            DB::statement("update \"{$table}\" set email = lower(email) where email <> lower(email)");
            DB::statement("alter table \"{$table}\" drop constraint if exists \"{$table}_email_unique\"");
            DB::statement("drop index if exists \"{$table}_email_unique\"");
            DB::statement("create unique index \"{$table}_email_lower_unique\" on \"{$table}\" (lower(email))");
        }
    }

    public function down(): void
    {
        foreach (['users', 'customers'] as $table) {
            DB::statement("drop index if exists \"{$table}_email_lower_unique\"");
            DB::statement("alter table \"{$table}\" add constraint \"{$table}_email_unique\" unique (email)");
        }
    }
};
