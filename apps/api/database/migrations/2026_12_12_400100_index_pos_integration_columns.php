<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes for the POS integration columns on existing tables, built
 * concurrently so the tables stay writable meanwhile. A re-run after a failed
 * concurrent build first drops the INVALID index it left behind.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        // "Is an earlier event of this order still waiting?" (in-order sending).
        'partner_webhook_deliveries_ordering' => "create index concurrently if not exists partner_webhook_deliveries_ordering on partner_webhook_deliveries (partner_webhook_endpoint_id, ordering_key, id) where ordering_key is not null and status in ('pending', 'failed')",
        'partner_webhook_endpoints_pos_connection' => 'create unique index concurrently if not exists partner_webhook_endpoints_pos_connection on partner_webhook_endpoints (pos_connection_id) where pos_connection_id is not null',
        'partner_api_keys_pos_connection' => 'create index concurrently if not exists partner_api_keys_pos_connection on partner_api_keys (pos_connection_id) where pos_connection_id is not null',
        'menu_categories_external_id' => 'create index concurrently if not exists menu_categories_external_id on menu_categories (restaurant_id, external_id) where external_id is not null',
        'menu_items_external_id' => 'create index concurrently if not exists menu_items_external_id on menu_items (external_id) where external_id is not null',
        'menu_item_modifiers_external_id' => 'create index concurrently if not exists menu_item_modifiers_external_id on menu_item_modifiers (external_id) where external_id is not null',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $create) {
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
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index concurrently if exists {$name}");
        }
    }
};
