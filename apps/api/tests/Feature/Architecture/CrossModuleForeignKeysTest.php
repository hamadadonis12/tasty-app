<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ModuleTables;
use Tests\TestCase;

/**
 * Foreign keys across module lines (tracker N-09, G-85, G-182;
 * docs/architecture/service-boundaries.md).
 *
 * One database is the decision for now (docs/architecture/decisions.md), so
 * a key from one module's table to another's is allowed. But every such key
 * is something a later database split has to drop and replace with an id
 * checked by the owner, so their number may only go down: today's are frozen
 * in KNOWN, a new one fails here, and one that is gone must be taken off the
 * list. Keys to Platform tables (cities, audit log) are not counted: every
 * module may use the Platform. Keys to `users` are: the code may read the
 * acting login everywhere, but a split database cannot point at it.
 *
 * Reads the live schema the migrations build, not the migration files, so
 * `constrained()` guessing a table name cannot fool it.
 */
final class CrossModuleForeignKeysTest extends TestCase
{
    use RefreshDatabase;

    /** "table.column -> table", grouped "owner -> owner". */
    private const KNOWN = [
        // Catalogue -> Customers
        'order_ratings.customer_id -> customers',
        // Catalogue -> Drivers
        'order_ratings.driver_id -> drivers',
        // Catalogue -> Identity
        'branch_closures.created_by -> users',
        'order_ratings.moderated_by -> users',
        'promotion_events.actor_id -> users',
        'promotions.created_by -> users',
        'promotions.updated_by -> users',
        'restaurant_applications.decided_by -> users',
        'restaurant_users.user_id -> users',
        // Catalogue -> Ordering
        'order_ratings.order_id -> orders',
        // Customers -> Catalogue
        'customer_favourites.restaurant_id -> restaurants',
        'discount_codes.restaurant_id -> restaurants',
        // Customers -> Identity
        'customers.user_id -> users',
        'discount_codes.created_by -> users',
        'loyalty_entries.actor_id -> users',
        // Customers -> Ordering
        'discount_redemptions.order_id -> orders',
        'loyalty_entries.order_id -> orders',
        'referrals.qualifying_order_id -> orders',
        // Drivers -> Identity
        'driver_documents.reviewed_by -> users',
        'driver_kyc_events.actor_id -> users',
        'drivers.kyc_decided_by -> users',
        'drivers.user_id -> users',
        // A fleet portal login goes with its account (docs/fleet/README.md).
        'fleet_members.user_id -> users',
        // Fulfilment -> Drivers
        'deliveries.driver_id -> drivers',
        'delivery_failures.driver_id -> drivers',
        'dispatch_attempt_rejections.driver_id -> drivers',
        'dispatch_offers.driver_id -> drivers',
        'driver_earnings.driver_id -> drivers',
        'handover_attempts.driver_id -> drivers',
        // Fulfilment -> Identity
        'delivery_events.actor_user_id -> users',
        'delivery_failures.resolved_by -> users',
        // Fulfilment -> Ordering
        'deliveries.order_id -> orders',
        'delivery_failures.order_id -> orders',
        // Notifications -> Identity
        'device_accounts.user_id -> users',
        'device_tokens.user_id -> users',
        'user_notifications.user_id -> users',
        // Ordering -> Catalogue
        'delivery_fee_rules.delivery_zone_id -> delivery_zones',
        'order_item_modifiers.menu_item_modifier_id -> menu_item_modifiers',
        'order_items.menu_combo_id -> menu_combos',
        'order_items.menu_item_id -> menu_items',
        'order_quotes.branch_id -> branches',
        'orders.branch_id -> branches',
        // Ordering -> Customers
        'order_quotes.customer_id -> customers',
        'orders.customer_address_id -> customer_addresses',
        'orders.customer_id -> customers',
        'orders.discount_code_id -> discount_codes',
        // Ordering -> Drivers
        'orders.cash_collected_by_driver_id -> drivers',
        // Ordering -> Identity
        'delivery_fee_rules.updated_by -> users',
        'order_adjustments.created_by -> users',
        'order_events.actor_user_id -> users',
        'orders.risk_released_by -> users',
        'tax_rates.updated_by -> users',
        // Payments -> Catalogue
        'commission_rules.restaurant_id -> restaurants',
        'settlement_adjustments.restaurant_id -> restaurants',
        'settlement_statements.restaurant_id -> restaurants',
        // Payments -> Customers
        'payments.customer_id -> customers',
        // Payments -> Drivers
        'driver_cash_entries.driver_id -> drivers',
        'settlement_adjustments.driver_id -> drivers',
        'settlement_statements.driver_id -> drivers',
        // Payments -> Fulfilment
        'settlement_lines.delivery_id -> deliveries',
        // Payments -> Identity
        'commission_rules.created_by -> users',
        'driver_cash_entries.actor_id -> users',
        'settlement_adjustments.created_by -> users',
        'settlement_statements.paid_by -> users',
        // Payments -> Ordering
        'driver_cash_entries.order_id -> orders',
        'payments.order_id -> orders',
        'reconciliation_mismatches.order_id -> orders',
        'settlement_adjustments.order_id -> orders',
        'settlement_lines.order_id -> orders',
        // Payments -> Support
        'settlement_adjustments.dispute_id -> disputes',
        // Platform -> Identity
        'audit_logs.actor_id -> users',
        'exchange_rates.created_by -> users',
        'feature_overrides.set_by -> users',
        'idempotency_keys.user_id -> users',
        'platform_settings.updated_by -> users',
        // Risk -> Customers
        'risk_flags.customer_id -> customers',
        // Risk -> Drivers
        'risk_flags.driver_id -> drivers',
        // Risk -> Identity
        'risk_flags.resolved_by -> users',
        // Risk -> Ordering
        'risk_flags.order_id -> orders',
        // Support -> Fulfilment
        'support_cases.delivery_id -> deliveries',
        // Support -> Identity
        'dispute_events.actor_id -> users',
        'disputes.assigned_to -> users',
        'disputes.opened_by -> users',
        'disputes.resolved_by -> users',
        'help_articles.updated_by -> users',
        'support_case_events.actor_id -> users',
        'support_cases.assigned_to -> users',
        'support_cases.requester_id -> users',
        'support_team_members.user_id -> users',
        // Support -> Ordering
        'disputes.order_id -> orders',
        'support_cases.order_id -> orders',
    ];

    /** @return list<string> every table the migrations create */
    private static function tables(): array
    {
        return array_map(fn (object $row): string => $row->name, DB::select("
            select c.relname as name
              from pg_class c
              join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema() and c.relkind in ('r', 'p') and not c.relispartition
             order by c.relname
        "));
    }

    /** @return list<string> foreign keys from one module's table to another's */
    private static function crossModuleKeys(): array
    {
        $owners = ModuleTables::owners();

        $keys = DB::select("
            select distinct src.relname as from_table, a.attname as from_column, dst.relname as to_table
              from pg_constraint c
              join pg_class src on src.oid = c.conrelid
              join pg_class dst on dst.oid = c.confrelid
              join pg_namespace n on n.oid = src.relnamespace
              join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
             where c.contype = 'f' and n.nspname = current_schema()
               and not src.relispartition and not dst.relispartition
             order by 1, 2, 3
        ");

        $found = [];
        foreach ($keys as $key) {
            $from = $owners[$key->from_table] ?? 'unknown';
            $to = $owners[$key->to_table] ?? 'unknown';

            if ($from !== $to && $to !== 'Platform') {
                $found[] = "{$key->from_table}.{$key->from_column} -> {$key->to_table}";
            }
        }

        return $found;
    }

    #[Test]
    public function every_table_has_an_owning_module(): void
    {
        $orphans = array_values(array_diff(self::tables(), array_keys(ModuleTables::owners())));

        $this->assertSame([], $orphans, 'Give these tables an owner in the "Modules" table of service-boundaries.md.');
    }

    #[Test]
    public function no_new_foreign_key_crosses_a_module_line(): void
    {
        $new = array_values(array_diff(self::crossModuleKeys(), self::KNOWN));

        $this->assertSame([], $new, "New foreign keys into another module's table. Keep the id without the key (the owner checks it), or - if the tables belong together - move the table to the same module in service-boundaries.md:\n".implode("\n", $new));
    }

    #[Test]
    public function every_known_cross_module_key_still_exists(): void
    {
        $gone = array_values(array_diff(self::KNOWN, self::crossModuleKeys()));

        $this->assertSame([], $gone, "These keys are gone: remove them from KNOWN.\n".implode("\n", $gone));
    }

    #[Test]
    public function a_new_cross_module_key_is_caught(): void
    {
        // The menu pointing at an order. Rolled back with the test's transaction.
        DB::statement('alter table menu_items add column probe_order_id bigint references orders (id)');

        $this->assertContains('menu_items.probe_order_id -> orders', self::crossModuleKeys());
        // A key inside one module is not counted.
        $this->assertNotContains('order_items.order_id -> orders', self::crossModuleKeys());
    }
}
