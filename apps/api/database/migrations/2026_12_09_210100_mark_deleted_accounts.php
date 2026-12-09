<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A deleted account says so (PR #60 review, tracker NF-166).
 *
 * A customer who deleted their account was only suspended, so support saw
 * "Suspended" and could reinstate the login or give it goodwill points.
 * users.account_deleted_at marks the deletion itself; the admin console
 * shows "Deleted" and every support action on the account is refused.
 *
 * Accounts deleted before this are found by the address AccountDeletion
 * gives them (deleted-<public id>@deleted.invalid) and dated by their
 * suspension, which happened in the same transaction.
 *
 * Outside a transaction: the column is added (instant) and committed first,
 * so the backfill's scan of users does not hold the table's exclusive lock.
 * Both steps can be run again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'account_deleted_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestampTz('account_deleted_at')->nullable();
            });
        }

        DB::statement(<<<'SQL'
            update users
            set account_deleted_at = coalesce(suspended_at, updated_at, now())
            where account_deleted_at is null
              and email like 'deleted-%@deleted.invalid'
            SQL);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'account_deleted_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('account_deleted_at');
            });
        }
    }
};
