<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * An index on every foreign key, and on the busiest query shapes.
 *
 * PostgreSQL indexes the referenced side of a foreign key, never the
 * referencing side. Forty-one columns had no usable index: every "orders for
 * this customer", every "items in this order", every modifier lookup scanned
 * its whole table - and so did every delete of a parent row, because the
 * database has to look for children before it can refuse or cascade. Five of
 * them were covered only by a partial index, which helps only the queries that
 * match its predicate: deliveries.order_id was indexed for live deliveries
 * and scanned for every finished one.
 *
 * Built CONCURRENTLY, so a production table is not locked against writes
 * while its index builds. That cannot run inside a transaction, hence
 * $withinTransaction = false; IF NOT EXISTS makes a re-run after a partial
 * failure safe.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var array<int, array{0: string, 1: array<int, string>}> */
    private array $indexes = [
        // Foreign keys with no index at all.
        ['users', ['suspended_by']],
        ['role_has_permissions', ['role_id']],
        ['idempotency_keys', ['user_id']],
        ['restaurant_users', ['user_id']],
        ['branches', ['delivery_zone_id']],
        ['branches', ['restaurant_id']],
        ['restaurant_user_branches', ['branch_id']],
        ['branch_closures', ['created_by']],
        ['menu_items', ['menu_category_id']],
        ['menu_item_modifier_groups', ['menu_item_id']],
        ['menu_item_modifiers', ['menu_item_modifier_group_id']],
        ['branch_menu_items', ['menu_item_id']],
        ['customers', ['user_id']],
        ['customer_addresses', ['customer_id']],
        ['orders', ['customer_address_id']],
        ['order_items', ['menu_item_id']],
        ['order_items', ['order_id']],
        ['order_item_modifiers', ['menu_item_modifier_id']],
        ['order_item_modifiers', ['order_item_id']],
        ['drivers', ['current_location_id']],
        ['drivers', ['kyc_decided_by']],
        ['driver_documents', ['driver_id']],
        ['driver_documents', ['reviewed_by']],
        ['driver_kyc_events', ['actor_id']],
        ['driver_kyc_events', ['driver_id']],
        ['dispatch_attempts', ['delivery_id']],
        ['dispatch_attempt_rejections', ['dispatch_attempt_id']],
        ['dispatch_attempt_rejections', ['driver_id']],
        ['handover_attempts', ['driver_id']],
        ['promotions', ['branch_id']],
        ['promotions', ['created_by']],
        ['promotions', ['restaurant_id']],
        ['promotions', ['updated_by']],
        ['promotion_events', ['actor_id']],
        ['promotion_events', ['promotion_id']],
        ['loyalty_entries', ['actor_id']],

        // Foreign keys covered only by a partial index (row 35).
        ['deliveries', ['order_id']],
        ['deliveries', ['driver_id']],
        ['dispatch_offers', ['delivery_id']],
        ['loyalty_entries', ['order_id']],

        // The busiest query shapes (row 42). customer_id leads the first,
        // which also covers the last partial-only foreign key.
        ['orders', ['customer_id', 'status']],
        ['orders', ['branch_id', 'delivered_at']],
        ['dispatch_offers', ['status', 'expires_at']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as [$table, $columns]) {
            $name = $this->name($table, $columns);
            $list = implode(', ', array_map(fn (string $c): string => "\"{$c}\"", $columns));

            DB::statement("create index concurrently if not exists \"{$name}\" on \"{$table}\" ({$list})");
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as [$table, $columns]) {
            DB::statement('drop index concurrently if exists "'.$this->name($table, $columns).'"');
        }
    }

    private function name(string $table, array $columns): string
    {
        return $table.'_'.implode('_', $columns).'_fk_index';
    }
};
