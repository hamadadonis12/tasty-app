<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discount codes the customer app may show on its Offers screen and on
 * restaurant rows (customer app "Deals" section).
 *
 * Off for every existing code: a code handed to one partner or one
 * influencer must not appear for everybody just because this column was
 * added. An administrator turns it on per code. A boolean with a constant
 * default: PostgreSQL adds it without rewriting the table.
 *
 * The same column came with "My codes" (2026_12_12_100100_discount_codes_for_
 * my_codes, plan A2), which runs first and owns it: here it is added only
 * where that one has not, and never dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('discount_codes', 'advertised')) {
            return;
        }

        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->boolean('advertised')->default(false);
        });
    }

    public function down(): void
    {
        // The column belongs to 2026_12_12_100100_discount_codes_for_my_codes.
    }
};
