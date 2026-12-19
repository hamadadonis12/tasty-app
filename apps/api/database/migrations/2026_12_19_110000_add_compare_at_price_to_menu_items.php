<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The price a dish was before a discount, shown crossed out beside today's
 * price (HungerStation comparison: "41.42 → 28.99"). Set by the restaurant;
 * null for no crossed-out price. Only shown when it is above the price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table): void {
            $table->bigInteger('compare_at_centimes')->nullable();
        });
        DB::statement('alter table menu_items add constraint menu_items_compare_at_positive check (compare_at_centimes is null or compare_at_centimes >= 0)');
    }

    public function down(): void
    {
        DB::statement('alter table menu_items drop constraint if exists menu_items_compare_at_positive');
        Schema::table('menu_items', function (Blueprint $table): void {
            $table->dropColumn('compare_at_centimes');
        });
    }
};
