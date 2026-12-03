<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Delivery fees and tax as data an administrator sets (audit G-115).
 *
 * The delivery fee was two numbers in the server's .env and there was no tax
 * at all, so every pricing decision needed a developer and a deployment.
 *
 * - delivery_fee_rules: one rule per delivery zone, or one default rule with
 *   no zone. A rule prices by a base plus a per-ring amount, or by distance
 *   bands, and can set a minimum order and a small-order fee.
 * - tax_rates: a VAT rate per country, or per city within it.
 * - branches get a city and country so the right tax rate can be found.
 * - orders keep what they were charged: the small-order fee, the tax amount
 *   and the rate and label used, so a rate changed next month cannot rewrite
 *   an old receipt.
 *
 * With no rule and no rate configured, prices are exactly what they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_fee_rules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // Null: the default rule for every zone without its own.
            $table->foreignId('delivery_zone_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->bigInteger('base_fee_centimes')->default(0);
            $table->bigInteger('per_ring_centimes')->default(0);
            $table->bigInteger('max_fee_centimes')->nullable();
            // [{"up_to_rings": 3, "fee_centimes": 100000}, ...] - replaces
            // base + per ring when present.
            $table->jsonb('distance_bands')->nullable();
            $table->bigInteger('minimum_order_centimes')->nullable();
            $table->bigInteger('small_order_threshold_centimes')->nullable();
            $table->bigInteger('small_order_fee_centimes')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('delivery_zone_id');
            $table->index('updated_by');
        });

        // One active rule per zone, and one active default.
        DB::statement('create unique index one_active_fee_rule_per_zone on delivery_fee_rules (delivery_zone_id) where active and delivery_zone_id is not null');
        DB::statement('create unique index one_active_default_fee_rule on delivery_fee_rules ((true)) where active and delivery_zone_id is null');
        DB::statement('alter table delivery_fee_rules add constraint delivery_fee_rules_amounts_not_negative check (
            base_fee_centimes >= 0 and per_ring_centimes >= 0
            and coalesce(max_fee_centimes, 0) >= 0 and coalesce(minimum_order_centimes, 0) >= 0
            and coalesce(small_order_threshold_centimes, 0) >= 0 and coalesce(small_order_fee_centimes, 0) >= 0)');

        Schema::create('tax_rates', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->char('country_code', 2);
            // Null: the whole country.
            $table->string('city', 120)->nullable();
            $table->string('label', 60)->default('VAT');
            // 1600 = 16%.
            $table->unsignedInteger('rate_basis_points');
            // Prices already include the tax (it is shown, not added).
            $table->boolean('inclusive')->default(false);
            // Whether the delivery and small-order fees are taxed too.
            $table->boolean('applies_to_fees')->default(false);
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('updated_by');
        });

        DB::statement('create unique index one_active_tax_rate_per_place on tax_rates (country_code, lower(coalesce(city, \'\'))) where active');
        DB::statement('alter table tax_rates add constraint tax_rates_rate_in_range check (rate_basis_points between 0 and 10000)');

        Schema::table('branches', function (Blueprint $table): void {
            $table->string('city', 120)->nullable();
            $table->char('country_code', 2)->default('CD');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->bigInteger('small_order_fee_centimes')->default(0);
            $table->bigInteger('tax_centimes')->default(0);
            $table->unsignedInteger('tax_rate_basis_points')->nullable();
            $table->boolean('tax_inclusive')->default(false);
            $table->string('tax_label', 60)->nullable();
        });

        DB::statement('alter table orders add constraint orders_fees_and_tax_not_negative check (small_order_fee_centimes >= 0 and tax_centimes >= 0)');
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('delivery_fee_rules', 'tax_rates');

        DB::statement('alter table orders drop constraint if exists orders_fees_and_tax_not_negative');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['small_order_fee_centimes', 'tax_centimes', 'tax_rate_basis_points', 'tax_inclusive', 'tax_label']);
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn(['city', 'country_code']);
        });
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('delivery_fee_rules');
    }
};
