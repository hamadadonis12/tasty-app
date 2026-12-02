<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The monthly clean-up of the audit trail can never reach rows younger than a
 * year, whatever the session asks for (audit N-02). The retention period
 * used to come only from a session setting, so anything able to run a query
 * could set it to zero days and delete the whole trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function audit_logs_append_only() returns trigger
            language plpgsql as $$
            begin
                if tg_op = 'DELETE'
                    and current_setting('tastylife.audit_prune', true) = 'on'
                    and old.created_at < now() - make_interval(days => greatest(
                        coalesce(nullif(current_setting('tastylife.audit_retention_days', true), '')::int, 730),
                        365
                    ))
                then
                    return old;
                end if;

                raise exception 'audit_logs is append-only: % refused', tg_op
                    using errcode = 'insufficient_privilege';
            end;
            $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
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
        SQL);
    }
};
