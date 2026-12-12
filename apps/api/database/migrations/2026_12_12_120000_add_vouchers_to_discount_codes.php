<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Vouchers on top of discount codes (close-out: vouchers and promotions).
 *
 * - voucher_batches: many single-use codes made at once (for a flyer, a
 *   partner, a street team), with one set of rules shared by all of them.
 * - discount_codes gains: the batch it came from; a budget (the most money
 *   it may give away in total, in the code's currency) and what it has given
 *   so far; who pays for the discount (TastyLife, the restaurant, or shared
 *   with a restaurant share); and two eligibility rules: at most N earlier
 *   orders, and no order for at least N days (to win customers back).
 * - discount_redemptions gains: the restaurant's part of each discount, so a
 *   restaurant-funded code shows on that restaurant's statement.
 *
 * Every new column is nullable or has a constant default: instant on a live
 * table. The rule on funded_by is added NOT VALID and then validated, so
 * existing rows are checked without holding a long lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voucher_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name', 120);
            $table->string('prefix', 8);
            $table->unsignedInteger('quantity');
            // No foreign key: users belong to Identity (CrossModuleForeignKeysTest).
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestampsTz();
        });

        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->foreignId('voucher_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('budget_minor')->nullable();
            $table->bigInteger('spent_minor')->default(0);
            $table->string('funded_by', 16)->default('platform');
            $table->unsignedInteger('restaurant_share_bps')->default(0);
            $table->unsignedInteger('max_previous_orders')->nullable();
            $table->unsignedInteger('lapsed_days')->nullable();
            $table->index('voucher_batch_id');
        });

        DB::statement("alter table discount_codes add constraint discount_codes_funded_by_known check (funded_by in ('platform', 'restaurant', 'shared')) not valid");
        DB::statement('alter table discount_codes validate constraint discount_codes_funded_by_known');
        DB::statement('alter table discount_codes add constraint discount_codes_share_range check (restaurant_share_bps <= 10000) not valid');
        DB::statement('alter table discount_codes validate constraint discount_codes_share_range');

        Schema::table('discount_redemptions', function (Blueprint $table): void {
            $table->bigInteger('restaurant_share_minor')->default(0);
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('voucher_batches');

        Schema::table('discount_redemptions', function (Blueprint $table): void {
            $table->dropColumn('restaurant_share_minor');
        });
        DB::statement('alter table discount_codes drop constraint if exists discount_codes_funded_by_known');
        DB::statement('alter table discount_codes drop constraint if exists discount_codes_share_range');
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('voucher_batch_id');
            $table->dropColumn(['budget_minor', 'spent_minor', 'funded_by', 'restaurant_share_bps', 'max_previous_orders', 'lapsed_days']);
        });
        Schema::dropIfExists('voucher_batches');
    }
};
