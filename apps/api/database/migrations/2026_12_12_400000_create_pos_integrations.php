<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * POS integrations (docs/integrations/pos-api.md).
 *
 * A restaurant branch connects its till (a POS company, or an aggregator
 * such as Deliverect) to TastyLife. The POS company is a partner app with
 * the `pos:integrate` scope (tracker G-126); this adds:
 *
 * - pos_connections: one branch and one POS provider, in production or in
 *   the sandbox. Its public id is the "location id" the POS sends with every
 *   call. An administrator creates it; the restaurant switches it on.
 * - pos_orders: what the POS was sent and answered for each order (its own
 *   order id, accepted or refused, preparation time). The kitchen portal
 *   reads it to know when an order needs a person instead (the fallback).
 *   Sandbox orders are only here: they are not real orders.
 * - pos_menu_imports: a menu sent by the POS, checked and applied in the
 *   background, with what changed.
 * - pos_idempotency_keys: a POS retrying a call gets the first answer.
 *
 * Columns added to existing tables (all nullable, so nothing is rewritten):
 * - partner_webhook_endpoints.pos_connection_id: the endpoint a connection
 *   sends its events to; the partner fan-out leaves such endpoints alone.
 * - partner_webhook_deliveries.ordering_key: events of one order are sent in
 *   order: a later one waits while an earlier one is still being retried.
 * - partner_api_keys.pos_connection_id: a key that works for one location.
 * - external_id on menu categories, items, option groups and options: the
 *   POS's own id (its PLU), so a menu sent again updates instead of copying.
 *
 * No foreign keys across modules (tracker N-09): branches, orders and
 * partner apps belong to other modules. The indexes on the existing, larger
 * tables are built concurrently in the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_connections', function (Blueprint $table): void {
            $table->id();
            // The location id given to the POS.
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('partner_app_id');
            $table->unsignedBigInteger('restaurant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 12)->default('production');
            // pending (made by an administrator), active, disabled.
            $table->string('status', 12)->default('pending');
            // The POS accepts orders itself: the kitchen portal does not ask staff to.
            $table->boolean('auto_accept')->default(false);
            // The POS's own name for the store, if it sends one.
            $table->string('external_location_id', 100)->nullable();
            $table->unsignedBigInteger('partner_webhook_endpoint_id')->nullable();
            // The last store status sent to the POS (store.status_changed).
            $table->string('last_store_status', 20)->nullable();
            $table->timestampTz('last_store_status_at')->nullable();
            $table->timestampTz('enabled_at')->nullable();
            $table->unsignedBigInteger('enabled_by')->nullable();
            $table->timestampTz('disabled_at')->nullable();
            $table->unsignedBigInteger('disabled_by')->nullable();
            $table->string('disabled_reason', 500)->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->index('partner_app_id');
            $table->index('restaurant_id');
        });

        DB::statement("alter table pos_connections add constraint pos_connections_environment check (environment in ('production', 'sandbox'))");
        DB::statement("alter table pos_connections add constraint pos_connections_status check (status in ('pending', 'active', 'disabled'))");
        // One POS per branch and environment, removed ones aside.
        DB::statement('create unique index pos_connections_one_per_branch on pos_connections (branch_id, environment) where removed_at is null');

        Schema::create('pos_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pos_connection_id')->constrained()->cascadeOnDelete();
            // The TastyLife order; null for a sandbox order, which is not real.
            $table->unsignedBigInteger('order_id')->nullable();
            $table->uuid('sandbox_id')->nullable()->unique();
            $table->jsonb('sandbox_payload')->nullable();
            $table->string('sandbox_status', 20)->nullable();
            $table->string('pos_order_id', 100)->nullable();
            // The order.created event: its delivery says whether the POS has the order.
            $table->uuid('created_event_id')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->unsignedSmallInteger('prep_minutes')->nullable();
            $table->timestampTz('estimated_ready_at')->nullable();
            $table->string('last_pos_status', 20)->nullable();
            $table->timestampsTz();

            $table->index(['pos_connection_id', 'created_at']);
        });

        DB::statement('create unique index pos_orders_one_per_order on pos_orders (order_id) where order_id is not null');

        Schema::create('pos_menu_imports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('pos_connection_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12)->default('queued');
            $table->boolean('dry_run')->default(false);
            $table->jsonb('payload');
            $table->jsonb('summary')->nullable();
            $table->jsonb('diff')->nullable();
            $table->jsonb('warnings')->nullable();
            $table->jsonb('errors')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index(['pos_connection_id', 'created_at']);
        });

        DB::statement("alter table pos_menu_imports add constraint pos_menu_imports_status check (status in ('queued', 'running', 'succeeded', 'failed'))");

        Schema::create('pos_idempotency_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pos_connection_id')->constrained()->cascadeOnDelete();
            $table->string('key', 191);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->jsonb('response_body')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at');

            $table->unique(['pos_connection_id', 'key']);
            $table->index('created_at');
        });

        Schema::table('partner_webhook_endpoints', function (Blueprint $table): void {
            $table->unsignedBigInteger('pos_connection_id')->nullable();
        });

        Schema::table('partner_webhook_deliveries', function (Blueprint $table): void {
            $table->string('ordering_key', 64)->nullable();
        });

        Schema::table('partner_api_keys', function (Blueprint $table): void {
            $table->unsignedBigInteger('pos_connection_id')->nullable();
        });

        foreach (['menu_categories', 'menu_items', 'menu_item_modifier_groups', 'menu_item_modifiers'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('external_id', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('pos_connections', 'pos_orders', 'pos_menu_imports');

        foreach (['menu_categories', 'menu_items', 'menu_item_modifier_groups', 'menu_item_modifiers'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('external_id'));
        }

        Schema::table('partner_api_keys', fn (Blueprint $table) => $table->dropColumn('pos_connection_id'));
        Schema::table('partner_webhook_deliveries', fn (Blueprint $table) => $table->dropColumn('ordering_key'));
        Schema::table('partner_webhook_endpoints', fn (Blueprint $table) => $table->dropColumn('pos_connection_id'));

        Schema::dropIfExists('pos_idempotency_keys');
        Schema::dropIfExists('pos_menu_imports');
        Schema::dropIfExists('pos_orders');
        Schema::dropIfExists('pos_connections');
    }
};
