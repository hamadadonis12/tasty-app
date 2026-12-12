<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The screen after delivery (HungerStation package "After ordering", item 3).
 *
 * - order_ratings.restaurant_tags / driver_tags: the quick tags the customer
 *   tapped ("Tasty", "Arrived hot", "Friendly"), as codes from a fixed list
 *   (OrderRatings::RESTAURANT_TAGS, DRIVER_TAGS). Words are chosen when shown.
 * - orders.rating_prompt_seen_at: when the "Rate your order" screen was
 *   shown on its own, so it is shown once only. The customer can still rate
 *   from the order page afterwards.
 *
 * Nullable columns without a default: adding them does not rewrite either
 * table, so this is safe on a live database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_ratings', function (Blueprint $table): void {
            $table->jsonb('restaurant_tags')->nullable();
            $table->jsonb('driver_tags')->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->timestampTz('rating_prompt_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('rating_prompt_seen_at');
        });

        Schema::table('order_ratings', function (Blueprint $table): void {
            $table->dropColumn(['restaurant_tags', 'driver_tags']);
        });
    }
};
