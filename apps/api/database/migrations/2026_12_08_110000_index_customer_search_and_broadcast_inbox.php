<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * Indexes for the support tools (tracker G-129, G-127/#51; review M3, L4),
 * built concurrently so the tables stay writable while they are made -
 * hence $withinTransaction = false, and IF NOT EXISTS so a re-run after a
 * partial failure finishes the job (the pattern of
 * 2026_11_09_110000_index_every_foreign_key).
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
        DB::statement('create index concurrently if not exists customers_phone_index on customers (phone)');

        try {
            DB::statement('create extension if not exists pg_trgm');
        } catch (Throwable $e) {
            Log::warning('pg_trgm could not be enabled; customer search matches the start of names and emails.', ['error' => $e->getMessage()]);
        }

        if (DB::selectOne("select 1 as present from pg_extension where extname = 'pg_trgm'") !== null) {
            DB::statement('create index concurrently if not exists customers_name_trgm_index on customers using gin (name gin_trgm_ops)');
            DB::statement('create index concurrently if not exists customers_email_trgm_index on customers using gin (email gin_trgm_ops)');
        } else {
            DB::statement('create index concurrently if not exists customers_name_prefix_index on customers (lower(name) text_pattern_ops)');
            DB::statement('create index concurrently if not exists customers_email_prefix_index on customers (lower(email) text_pattern_ops)');
        }

        DB::statement('create unique index concurrently if not exists user_notifications_broadcast_id_user_id_unique on user_notifications (broadcast_id, user_id)');
        DB::statement("create index concurrently if not exists loyalty_entries_goodwill_by_customer on loyalty_entries (customer_id, occurred_at) where reason = 'goodwill'");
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
