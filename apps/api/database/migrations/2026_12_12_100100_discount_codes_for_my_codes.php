<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Which discount codes customers are shown in the app.
 *
 * - `advertised`: may be shown to every customer in the app, in "My codes"
 *   (plan A2) and in the offers on a restaurant (plan F4). Off for the codes
 *   that exist today and for every new code unless an administrator turns it
 *   on, so a code handed to a few people is never shown to everyone.
 * - `customer_id`: a code given to one customer. Only that customer may use
 *   it (checked with the other limits, App\Application\Growth\DiscountCodes)
 *   and it is in their "My codes" without being advertised. Restricted on
 *   delete, like the customer's redemptions: accounts are closed, not deleted.
 *
 * A code given to one customer is never advertised: the check constraint
 * holds that, whatever writes the row.
 *
 * A boolean with a constant default and a nullable key: PostgreSQL adds both
 * without rewriting the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->boolean('advertised')->default(false);
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->index('customer_id');
        });

        DB::statement('alter table discount_codes add constraint discount_codes_advertised_not_personal
            check (not advertised or customer_id is null)');
    }

    public function down(): void
    {
        DB::statement('alter table discount_codes drop constraint if exists discount_codes_advertised_not_personal');

        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn('advertised');
        });
    }
};
