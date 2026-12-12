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
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->boolean('advertised')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->dropColumn('advertised');
        });
    }
};
