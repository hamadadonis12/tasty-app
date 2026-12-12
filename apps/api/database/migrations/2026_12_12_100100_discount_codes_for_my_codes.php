<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * "My codes" in the customer app (plan A2): which discount codes a customer
 * is shown.
 *
 * - `listed`: shown to every customer who may use it. Off for the codes
 *   that exist today, so a code that was handed to a few people is not
 *   suddenly shown to everyone; an administrator turns it on per code.
 * - `customer_id`: a code given to one customer. Only that customer may use
 *   it (checked with the other limits, App\Application\Growth\DiscountCodes)
 *   and it is in their list whether listed or not. Restricted on delete,
 *   like the customer's redemptions: accounts are closed, not deleted.
 *
 * A boolean with a constant default and a nullable key: PostgreSQL adds both
 * without rewriting the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->boolean('listed')->default(false);
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->index('customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn('listed');
        });
    }
};
