<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The audit trail cannot be edited or emptied from the database either.
 *
 * The model already refused updates and deletes, but that only binds the
 * application. These triggers refuse UPDATE, DELETE and TRUNCATE for any
 * connection, so neither a stray query, a console session nor an injected
 * statement can rewrite who did what.
 *
 * One exception: `audit:prune` may delete rows older than the retention
 * period, and only rows whose day has already been copied to the archive.
 * It announces itself by setting tastylife.audit_prune for its own
 * transaction. Someone with rights to drop a trigger can still remove all
 * this - which is why every day is also copied to a separate store
 * (audit:archive) that this database's credentials cannot change.
 *
 * actor_id no longer nulls itself when a user is deleted (that is an UPDATE
 * on the audit trail); deleting a user who appears in it is refused instead.
 * Accounts are suspended or anonymised, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table audit_logs drop constraint audit_logs_actor_id_foreign;
            alter table audit_logs add constraint audit_logs_actor_id_foreign
                foreign key (actor_id) references users (id) on delete restrict;

            create or replace function audit_logs_append_only() returns trigger
            language plpgsql as $$
            begin
                if tg_op = 'DELETE'
                    and current_setting('tastylife.audit_prune', true) = 'on'
                    and old.created_at < now() - make_interval(days => current_setting('tastylife.audit_retention_days', true)::int)
                then
                    return old;
                end if;

                raise exception 'audit_logs is append-only: % refused', tg_op
                    using errcode = 'insufficient_privilege';
            end;
            $$;

            create trigger audit_logs_append_only
                before update or delete on audit_logs
                for each row execute function audit_logs_append_only();

            create trigger audit_logs_no_truncate
                before truncate on audit_logs
                for each statement execute function audit_logs_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists audit_logs_no_truncate on audit_logs;
            drop trigger if exists audit_logs_append_only on audit_logs;
            drop function if exists audit_logs_append_only();

            alter table audit_logs drop constraint audit_logs_actor_id_foreign;
            alter table audit_logs add constraint audit_logs_actor_id_foreign
                foreign key (actor_id) references users (id) on delete set null;
        SQL);
    }
};
