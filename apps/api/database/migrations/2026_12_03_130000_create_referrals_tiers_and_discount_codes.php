<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Referrals, loyalty tiers and discount codes (audit G-127), built on the
 * loyalty ledger and promotions that already exist.
 *
 * Each has its limits in the database as well as in code: a referee can be
 * referred once, a discount code counts each order once, and a code used on a
 * cancelled order is released rather than spent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('code', 16)->unique();
            $table->timestampsTz();
        });

        /*
         * One row per referred customer. The referrer is rewarded once the
         * referee's first order is delivered - never at signup, which is what
         * a farm of fake accounts would exploit.
         */
        Schema::create('referrals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('referrer_customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('referee_customer_id')->unique()->constrained('customers')->restrictOnDelete();
            // pending | rewarded | void
            $table->string('status', 16)->default('pending');
            $table->string('void_code', 40)->nullable();
            $table->foreignId('qualifying_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->unsignedInteger('reward_points')->default(0);
            $table->timestampTz('rewarded_at')->nullable();
            $table->timestampsTz();

            $table->index(['referrer_customer_id', 'status']);
            $table->index('qualifying_order_id');
        });
        DB::statement("alter table referrals add constraint referrals_status_known check (status in ('pending', 'rewarded', 'void'))");
        DB::statement('alter table referrals add constraint referrals_not_self check (referrer_customer_id <> referee_customer_id)');

        // A referral reward is a ledger entry like any other.
        DB::statement('alter table loyalty_entries drop constraint if exists loyalty_entries_reason_known');
        DB::statement("alter table loyalty_entries add constraint loyalty_entries_reason_known check (reason in ('earned', 'redeemed', 'reversed', 'adjustment', 'bonus', 'referral')) not valid");
        DB::statement("create unique index one_referral_reward_per_order on loyalty_entries (order_id) where reason = 'referral' and order_id is not null");

        /*
         * Tiers over the ledger: a customer's tier is decided by the points
         * they earned in the last twelve months, and it raises what each
         * delivered order earns.
         */
        Schema::create('loyalty_tiers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('code', 40)->unique();
            $table->string('name_en', 60);
            $table->string('name_fr', 60);
            $table->unsignedInteger('min_points');
            // 100 = normal earning, 150 = half as much again.
            $table->unsignedSmallInteger('earn_multiplier_percent')->default(100);
            $table->timestampsTz();
        });
        DB::statement('alter table loyalty_tiers add constraint loyalty_tiers_multiplier check (earn_multiplier_percent between 100 and 300)');
        $now = now();
        foreach ([['bronze', 'Bronze', 'Bronze', 0, 100], ['silver', 'Silver', 'Argent', 500, 125], ['gold', 'Gold', 'Or', 2000, 150]] as [$code, $en, $fr, $min, $mult]) {
            DB::table('loyalty_tiers')->insert(['public_id' => (string) Str::uuid(), 'code' => $code, 'name_en' => $en,
                'name_fr' => $fr, 'min_points' => $min, 'earn_multiplier_percent' => $mult, 'created_at' => $now, 'updated_at' => $now]);
        }

        Schema::create('discount_codes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // Stored upper-case; customers type it however they like.
            $table->string('code', 32)->unique();
            // percent | fixed
            $table->string('kind', 16);
            $table->unsignedInteger('percent_bps')->default(0);
            $table->bigInteger('amount_minor')->default(0);
            $table->char('currency', 3);
            $table->bigInteger('min_subtotal_minor')->default(0);
            $table->bigInteger('max_discount_minor')->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->unsignedInteger('max_uses_total')->nullable();
            $table->unsignedInteger('max_uses_per_customer')->default(1);
            $table->boolean('first_order_only')->default(false);
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('uses_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('restaurant_id');
            $table->index('city_id');
            $table->index('created_by');
        });
        DB::statement("alter table discount_codes add constraint discount_codes_kind check ((kind = 'percent' and percent_bps between 1 and 10000) or (kind = 'fixed' and amount_minor > 0))");
        DB::statement("alter table discount_codes add constraint discount_codes_currency_known check (currency in ('CDF', 'USD'))");
        DB::statement('alter table discount_codes add constraint discount_codes_uses check (max_uses_total is null or uses_count <= max_uses_total)');

        Schema::create('discount_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('discount_code_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            // applied | released (the order was cancelled)
            $table->string('status', 16)->default('applied');
            $table->timestampsTz();

            $table->index(['discount_code_id', 'customer_id', 'status']);
            $table->index('customer_id');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('discount_code_id')->nullable()->constrained()->nullOnDelete();
            // The discount-code part of discount_centimes, which also holds
            // loyalty points spent.
            $table->bigInteger('code_discount_centimes')->default(0);
            $table->index('discount_code_id');
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('referrals', 'discount_redemptions');

        Schema::table('orders', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('discount_code_id');
            $t->dropColumn('code_discount_centimes');
        });
        Schema::dropIfExists('discount_redemptions');
        Schema::dropIfExists('discount_codes');
        Schema::dropIfExists('loyalty_tiers');
        DB::statement('drop index if exists one_referral_reward_per_order');
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('referral_codes');
    }
};
