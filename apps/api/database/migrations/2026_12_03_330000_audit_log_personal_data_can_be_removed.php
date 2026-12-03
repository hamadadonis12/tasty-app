<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Personal data in the audit trail can be removed after a while (audit NF-051).
 *
 * Entries kept every caller's IP address, and staff email addresses in their
 * details, for as long as the entry existed - and the database refuses to
 * change an entry - so a request to erase someone's data could not be met.
 *
 * The append-only rule gains one narrow exception, like the one audit:prune
 * already has. `audit:anonymise` announces itself for its own transaction
 * (tastylife.audit_anonymise) and may then, on entries older than the
 * configured age and never younger than 30 days whatever the session says:
 *
 *   - empty ip_address, and
 *   - remove the keys email, phone, first_name and last_name from before
 *     and after.
 *
 * Every other column must stay exactly as it was, so who did what, to what
 * and when can still not be rewritten. The list of keys is fixed here, not
 * read from the session, so a connection cannot widen it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function audit_logs_append_only() returns trigger
            language plpgsql as $$
            declare
                personal constant text[] := array['email', 'phone', 'first_name', 'last_name'];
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

                if tg_op = 'UPDATE'
                    and current_setting('tastylife.audit_anonymise', true) = 'on'
                    and old.created_at < now() - make_interval(days => greatest(
                        coalesce(nullif(current_setting('tastylife.audit_personal_data_days', true), '')::int, 90),
                        30
                    ))
                    and new.id = old.id
                    and new.public_id = old.public_id
                    and new.actor_id is not distinct from old.actor_id
                    and new.actor_role is not distinct from old.actor_role
                    and new.action = old.action
                    and new.subject_type is not distinct from old.subject_type
                    and new.subject_id is not distinct from old.subject_id
                    and new.reason is not distinct from old.reason
                    and new.created_at is not distinct from old.created_at
                    and new.updated_at is not distinct from old.updated_at
                    and new.ip_address is null
                    and new.before is not distinct from (old.before - personal)
                    and new.after is not distinct from (old.after - personal)
                then
                    return new;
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
};
