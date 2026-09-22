<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_categories', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['restaurant_id', 'position']);
        });

        Schema::create('menu_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('menu_category_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();

            // Centimes CDF as an integer. Money is never a float: 0.1 + 0.2 is
            // not 0.3, and a rounding drift in a price is a drift in revenue.
            $table->integer('price_centimes');

            $table->string('image_path')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('menu_item_modifier_groups', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedTinyInteger('min_select')->default(0);
            $table->unsignedTinyInteger('max_select')->default(1);
            $table->boolean('required')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('menu_item_modifiers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('menu_item_modifier_group_id')->constrained('menu_item_modifier_groups', indexName: 'mim_group_fk')->cascadeOnDelete();
            $table->string('name');
            $table->integer('price_delta_centimes')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        /*
         * Availability and stock live per branch, not per item.
         *
         * The same burger can be sold out in Gombe and on the shelf in Limete.
         * Item text and price are restaurant-wide; whether you can order one
         * right now is a question about a specific kitchen.
         */
        Schema::create('branch_menu_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();

            // available | out_of_stock_until_open | hidden
            $table->string('availability')->default('available');

            // Set when availability is out_of_stock_until_open, resolved from
            // the branch schedule at the moment of the change.
            $table->timestamp('out_of_stock_until')->nullable();

            $table->integer('stock_count')->nullable();
            $table->integer('low_stock_threshold')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'menu_item_id']);
            $table->index(['branch_id', 'availability']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_menu_items');
        Schema::dropIfExists('menu_item_modifiers');
        Schema::dropIfExists('menu_item_modifier_groups');
        Schema::dropIfExists('menu_items');
        Schema::dropIfExists('menu_categories');
    }
};
