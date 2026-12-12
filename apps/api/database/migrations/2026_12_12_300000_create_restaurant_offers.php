<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Offers a restaurant runs itself (restaurant portal, "Offers").
 *
 * A percentage or an amount off (the whole menu, some categories or some
 * dishes), free delivery, or "buy X, get Y free", with a minimum order,
 * opening dates, happy-hour times and limits on how often it is used. The
 * restaurant pays for these: the money comes off its statement
 * (settlement_lines.offer_minor), not TastyLife's.
 *
 * They follow the same life as Explore promotions (scheduled, active, paused,
 * stopped, expired: App\Domain\Promotions\PromotionState), plus a review: when
 * administrators ask to approve offers first, a new or changed offer waits
 * until one does.
 *
 * References to people and orders are plain numbers, not foreign keys: users,
 * customers and orders belong to other modules (CrossModuleForeignKeysTest).
 *
 * orders.offer_id says which offer an order used; offer_discount_centimes is
 * what it took off (food and delivery together) and is part of
 * discount_centimes; offer_terms keeps what the offer gave at the time (kind,
 * amounts, scope), so its words can be written again in any language later
 * without storing a sentence (lang/README.md).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('offers')) {
            Schema::create('offers', function (Blueprint $table): void {
                $table->id();
                $table->uuid('public_id')->unique();
                $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
                // Null: every branch of the restaurant.
                $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
                // The owner's own name for it. Never shown to customers.
                $table->string('name', 80);
                // percent | fixed | free_delivery | buy_x_get_y
                $table->string('kind', 16);
                $table->unsignedInteger('percent_bps')->default(0);
                $table->bigInteger('amount_minor')->default(0);
                $table->bigInteger('max_discount_minor')->nullable();
                $table->unsignedSmallInteger('buy_quantity')->default(0);
                $table->unsignedSmallInteger('get_quantity')->default(0);
                $table->char('currency', 3);
                // menu | categories | items, with the menu ids in target_ids.
                $table->string('scope', 16)->default('menu');
                $table->jsonb('target_ids')->nullable();
                $table->bigInteger('min_subtotal_minor')->default(0);
                // Happy hours: [{days: [1..7], from: "HH:MM", to: "HH:MM"}], on the branch's clock.
                $table->jsonb('schedule')->nullable();
                $table->timestampTz('starts_at');
                $table->timestampTz('ends_at')->nullable();
                $table->unsignedInteger('max_uses_total')->nullable();
                $table->unsignedInteger('max_uses_per_customer')->nullable();
                $table->unsignedInteger('uses_count')->default(0);
                $table->string('state', 16)->default('scheduled');
                // approved | pending | rejected
                $table->string('review_status', 16)->default('approved');
                $table->string('review_note', 500)->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestampTz('reviewed_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestampsTz();

                $table->index(['restaurant_id', 'state']);
                $table->index('branch_id');
                $table->index(['review_status', 'state']);
            });

            DB::statement("alter table offers add constraint offers_kind_known check (
                (kind = 'percent' and percent_bps between 1 and 10000)
                or (kind = 'fixed' and amount_minor > 0)
                or (kind = 'free_delivery')
                or (kind = 'buy_x_get_y' and buy_quantity between 1 and 20 and get_quantity between 1 and 20))");
            DB::statement("alter table offers add constraint offers_scope_known check (scope in ('menu', 'categories', 'items'))");
            DB::statement("alter table offers add constraint offers_state_known check (state in ('scheduled', 'active', 'paused', 'stopped', 'expired'))");
            DB::statement("alter table offers add constraint offers_review_known check (review_status in ('approved', 'pending', 'rejected'))");
            DB::statement('alter table offers add constraint offers_window check (ends_at is null or ends_at > starts_at)');
            DB::statement('alter table offers add constraint offers_uses check (max_uses_total is null or uses_count <= max_uses_total)');
            DB::statement("alter table offers add constraint offers_currency_known check (currency in ('CDF', 'USD'))");
        }

        if (! Schema::hasTable('offer_redemptions')) {
            Schema::create('offer_redemptions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('offer_id')->constrained()->restrictOnDelete();
                $table->unsignedBigInteger('order_id')->unique();
                $table->unsignedBigInteger('customer_id');
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                // applied | released (the order was cancelled)
                $table->string('status', 16)->default('applied');
                $table->timestampsTz();

                $table->index(['offer_id', 'customer_id', 'status']);
                $table->index('customer_id');
            });
            DB::statement("alter table offer_redemptions add constraint offer_redemptions_status_known check (status in ('applied', 'released'))");
        }

        DB::statement('alter table orders add column if not exists offer_id bigint null');
        DB::statement('alter table orders add column if not exists offer_discount_centimes bigint not null default 0');
        DB::statement('alter table orders add column if not exists offer_terms jsonb null');
        DB::statement('alter table orders drop constraint if exists orders_offer_discount_known');
        DB::statement('alter table orders add constraint orders_offer_discount_known check (offer_discount_centimes >= 0 and offer_discount_centimes <= discount_centimes) not valid');
        DB::statement('alter table orders validate constraint orders_offer_discount_known');
        $this->concurrentIndex('orders_offer_id_index', 'create index concurrently if not exists orders_offer_id_index on orders (offer_id) where offer_id is not null');

        // What an offer took off, paid by the restaurant: less on its statement.
        DB::statement('alter table settlement_lines add column if not exists offer_minor bigint not null default 0');
        DB::statement('alter table settlement_statements add column if not exists offers_minor bigint not null default 0');
        DB::statement('alter table settlement_lines drop constraint if exists settlement_lines_offer_known');
        DB::statement('alter table settlement_lines add constraint settlement_lines_offer_known check (offer_minor >= 0) not valid');
        DB::statement('alter table settlement_lines validate constraint settlement_lines_offer_known');
        // The statement's net now takes the offers off too. Every existing
        // statement has offers_minor = 0, so it still holds for them.
        DB::statement('alter table settlement_statements drop constraint if exists settlement_statements_net');
        DB::statement('alter table settlement_statements add constraint settlement_statements_net check (net_minor = gross_minor - commission_minor + adjustments_minor - cash_held_minor - offers_minor) not valid');
        DB::statement('alter table settlement_statements validate constraint settlement_statements_net');
    }

    public function down(): void
    {
        if (DB::table('offer_redemptions')->exists() || DB::table('settlement_lines')->where('offer_minor', '>', 0)->exists()) {
            throw new RuntimeException('Offers have been used on orders or statements. Rolling back would lose what restaurants paid for. This migration refuses.');
        }

        DB::statement('alter table settlement_statements drop constraint if exists settlement_statements_net');
        DB::statement('alter table settlement_statements add constraint settlement_statements_net check (net_minor = gross_minor - commission_minor + adjustments_minor - cash_held_minor) not valid');
        DB::statement('alter table settlement_statements validate constraint settlement_statements_net');
        DB::statement('alter table settlement_statements drop column if exists offers_minor');
        DB::statement('alter table settlement_lines drop constraint if exists settlement_lines_offer_known');
        DB::statement('alter table settlement_lines drop column if exists offer_minor');
        DB::statement('drop index concurrently if exists orders_offer_id_index');
        DB::statement('alter table orders drop constraint if exists orders_offer_discount_known');
        DB::statement('alter table orders drop column if exists offer_terms');
        DB::statement('alter table orders drop column if exists offer_discount_centimes');
        DB::statement('alter table orders drop column if exists offer_id');
        Schema::dropIfExists('offer_redemptions');
        Schema::dropIfExists('offers');
    }

    /** A concurrent build left INVALID by a failed run is dropped and built again. */
    private function concurrentIndex(string $name, string $create): void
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
};
