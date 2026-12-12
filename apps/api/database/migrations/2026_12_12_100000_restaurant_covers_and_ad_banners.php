<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Restaurant cover photos and promoted banners (owner request: "like
 * HungerStation, in TastyLife's own colours").
 *
 * Covers and logos
 * - restaurants.cover_path and logo_path have existed since the first
 *   migration but nothing wrote them. Each upload is now stored in several
 *   sizes (1200 and 600 pixels wide, WebP and JPEG); the *_variants column
 *   lists those files, so the API can hand the app the right one.
 * - branches get their own cover, for a branch that looks different from the
 *   rest. Without one, the restaurant's cover is shown.
 *   Nullable columns with no default: no table rewrite, safe on a live table.
 *
 * Banners ("ads")
 * - ad_banners: one promoted banner. Where it shows (home carousel or the
 *   "Picked for you" row), what a tap opens (a restaurant, a dish, a cuisine,
 *   a promo code or a screen of the app), when it runs, its order and
 *   whether it is switched on.
 * - ad_banner_cities / ad_banner_zones: where it shows. None means
 *   everywhere.
 * - ad_banner_daily_stats: how many times it was seen and tapped, one row
 *   per banner per day. Counts only: no customer, no phone, no address.
 *
 * A promo code is kept as text, without a key to discount_codes: those belong
 * to the Customers module (docs/architecture/service-boundaries.md), and the
 * code is checked as usual when the customer types it at checkout. User ids
 * (who created, who changed) are kept without a key for the same reason.
 *
 * New, empty tables: created with their constraints directly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->jsonb('cover_variants')->nullable();
            $table->jsonb('logo_variants')->nullable();
        });

        Schema::table('branches', function (Blueprint $table): void {
            $table->string('cover_path')->nullable();
            $table->jsonb('cover_variants')->nullable();
        });

        Schema::create('ad_banners', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // Read aloud by screen readers; also the console's name for it.
            $table->string('title', 120);
            $table->string('image_path')->nullable();
            $table->jsonb('image_variants')->nullable();
            $table->string('placement', 20);
            $table->string('target_type', 20);
            $table->foreignId('target_restaurant_id')->nullable()->constrained('restaurants')->cascadeOnDelete();
            $table->foreignId('target_menu_item_id')->nullable()->constrained('menu_items')->cascadeOnDelete();
            $table->foreignId('target_cuisine_id')->nullable()->constrained('cuisines')->cascadeOnDelete();
            $table->string('target_promo_code', 40)->nullable();
            $table->string('target_app_path', 120)->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['placement', 'active', 'starts_at']);
            // Every foreign key indexed (SchemaRulesTest): a restaurant, dish
            // or cuisine deleted finds its banners without a full scan.
            $table->index('target_restaurant_id');
            $table->index('target_menu_item_id');
            $table->index('target_cuisine_id');
        });

        DB::statement("alter table ad_banners add constraint ad_banners_placement check (placement in ('home_carousel', 'picked_for_you'))");
        DB::statement("alter table ad_banners add constraint ad_banners_target_type check (target_type in ('restaurant', 'dish', 'cuisine', 'promo_code', 'app_link'))");
        DB::statement('alter table ad_banners add constraint ad_banners_window check (ends_at is null or ends_at > starts_at)');
        // The target the type names is always filled in.
        DB::statement(<<<'SQL'
            alter table ad_banners add constraint ad_banners_target_filled check (
                (target_type = 'restaurant' and target_restaurant_id is not null)
                or (target_type = 'dish' and target_menu_item_id is not null and target_restaurant_id is not null)
                or (target_type = 'cuisine' and target_cuisine_id is not null)
                or (target_type = 'promo_code' and target_promo_code is not null)
                or (target_type = 'app_link' and target_app_path is not null)
            )
            SQL);

        Schema::create('ad_banner_cities', function (Blueprint $table): void {
            $table->foreignId('ad_banner_id')->constrained('ad_banners')->cascadeOnDelete();
            $table->foreignId('city_id')->constrained('cities')->cascadeOnDelete();
            $table->primary(['ad_banner_id', 'city_id']);
            $table->index('city_id');
        });

        Schema::create('ad_banner_zones', function (Blueprint $table): void {
            $table->foreignId('ad_banner_id')->constrained('ad_banners')->cascadeOnDelete();
            $table->foreignId('delivery_zone_id')->constrained('delivery_zones')->cascadeOnDelete();
            $table->primary(['ad_banner_id', 'delivery_zone_id']);
            $table->index('delivery_zone_id');
        });

        Schema::create('ad_banner_daily_stats', function (Blueprint $table): void {
            $table->foreignId('ad_banner_id')->constrained('ad_banners')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('taps')->default(0);
            $table->primary(['ad_banner_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_banner_daily_stats');
        Schema::dropIfExists('ad_banner_zones');
        Schema::dropIfExists('ad_banner_cities');
        Schema::dropIfExists('ad_banners');

        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn(['cover_path', 'cover_variants']);
        });

        Schema::table('restaurants', function (Blueprint $table): void {
            $table->dropColumn(['cover_variants', 'logo_variants']);
        });
    }
};
