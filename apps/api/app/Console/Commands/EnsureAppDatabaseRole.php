<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Create or update the limited database account the running app uses
 * (audits G-70, N-02).
 *
 * The app used to connect as the database owner - a superuser - so anything
 * that could run a query through it could switch off the audit log's
 * protection, edit the trail and switch it back. This account can read and
 * write rows and nothing more: it owns no table, so it cannot disable a
 * trigger, alter a table or drop one. Migrations still run as the owner.
 *
 * Run by the migrate step on every deploy, so a new table is granted at once.
 */
final class EnsureAppDatabaseRole extends Command
{
    protected $signature = 'db:app-role {--role=tastylife_app}';

    protected $description = 'Create or update the limited database account used by the running app';

    public function handle(): int
    {
        $role = (string) $this->option('role');
        $password = (string) config('database.app_password', '');

        if (! preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role)) {
            $this->error('Role names use lower-case letters, digits and underscores.');

            return self::FAILURE;
        }

        if ($password === '') {
            $this->warn('APP_DB_PASSWORD is not set; the app keeps using the owner account.');

            return self::SUCCESS;
        }

        $quoted = DB::getPdo()->quote($password);
        $exists = DB::selectOne('select 1 as found from pg_roles where rolname = ?', [$role]) !== null;

        DB::unprepared(($exists ? "alter role {$role}" : "create role {$role}")
            ." with login nosuperuser nocreatedb nocreaterole noinherit noreplication nobypassrls password {$quoted}");

        $database = DB::getDatabaseName();
        DB::unprepared(<<<SQL
            grant connect on database "{$database}" to {$role};
            grant usage on schema public to {$role};
            grant select, insert, update, delete on all tables in schema public to {$role};
            grant usage, select, update on all sequences in schema public to {$role};
            alter default privileges in schema public grant select, insert, update, delete on tables to {$role};
            alter default privileges in schema public grant usage, select, update on sequences to {$role};
            revoke truncate on all tables in schema public from {$role};
        SQL);

        $this->info("Database account {$role} is ready.");

        return self::SUCCESS;
    }
}
