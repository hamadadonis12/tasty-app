<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * Indexes for the support tools (tracker G-129, G-127/#51; review M3, L4),
 * built concurrently so the tables stay writable while they are made -
 * hence $withinTransaction = false.
 *
 * A re-run after a partial failure finishes the job: a concurrent build that
 * fails leaves an INVALID index of that name behind, which IF NOT EXISTS
 * would then skip for good, so each index is first dropped if it exists but
 * is not valid (PR #60 review). A valid index is left alone - staging already
 * has user_notifications_broadcast_id_user_id_unique and
 * loyalty_entries_goodwill_by_customer from an earlier version of
 * 2026_12_08_100000.
 *
 * - customers.phone: a phone number typed into customer search is looked
 *   up exactly. There was no index on it at all.
 * - customers.name and customers.email: searched for any part of the text.
 *   With pg_trgm, trigram indexes serve "contains" (ILIKE '%x%'). pg_trgm
 *   ships with PostgreSQL (contrib, in the official images) and may be
 *   created by the database owner since PostgreSQL 13. Where it cannot be
 *   created, prefix indexes on lower() are built instead and the search
 *   matches the start of the name or email (CustomerDirectory checks).
 * - One inbox entry per person per message, and the goodwill cap read.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->index('customers_phone_index', 'create index concurrently if not exists customers_phone_index on customers (phone)');

        try {
            DB::statement('create extension if not exists pg_trgm');
        } catch (Throwable $e) {
            Log::warning('pg_trgm could not be enabled; customer search matches the start of names and emails.', ['error' => $e->getMessage()]);
        }

        if (DB::selectOne("select 1 as present from pg_extension where extname = 'pg_trgm'") !== null) {
            $this->index('customers_name_trgm_index', 'create index concurrently if not exists customers_name_trgm_index on customers using gin (name gin_trgm_ops)');
            $this->index('customers_email_trgm_index', 'create index concurrently if not exists customers_email_trgm_index on customers using gin (email gin_trgm_ops)');
        } else {
            $this->index('customers_name_prefix_index', 'create index concurrently if not exists customers_name_prefix_index on customers (lower(name) text_pattern_ops)');
            $this->index('customers_email_prefix_index', 'create index concurrently if not exists customers_email_prefix_index on customers (lower(email) text_pattern_ops)');
        }

        $this->index('user_notifications_broadcast_id_user_id_unique', 'create unique index concurrently if not exists user_notifications_broadcast_id_user_id_unique on user_notifications (broadcast_id, user_id)');
        $this->index('loyalty_entries_goodwill_by_customer', "create index concurrently if not exists loyalty_entries_goodwill_by_customer on loyalty_entries (customer_id, occurred_at) where reason = 'goodwill'");
    }

    /**
     * Drop an INVALID leftover of a failed concurrent build, then build.
     */
    private function index(string $name, string $create): void
    {
        $invalid = DB::selectOne(<<<'SQL'
            select 1 as present
            from pg_index i
            join pg_class c on c.oid = i.indexrelid
            join pg_namespace n on n.oid = c.relnamespace
            where c.relname = ? and n.nspname = current_schema() and not i.indisvalid
            SQL, [$name]);

        if ($invalid !== null) {
            DB::statement("drop index concurrently if exists {$name}");
        }

        DB::statement($create);
    }

    public function down(): void
    {
        foreach ([
            'loyalty_entries_goodwill_by_customer',
            'user_notifications_broadcast_id_user_id_unique',
            'customers_email_prefix_index',
            'customers_name_prefix_index',
            'customers_email_trgm_index',
            'customers_name_trgm_index',
            'customers_phone_index',
        ] as $index) {
            DB::statement("drop index concurrently if exists {$index}");
        }
        // pg_trgm is left in place: other indexes may use it.
    }
};
