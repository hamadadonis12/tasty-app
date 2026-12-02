<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the order was, at the moment it was placed.
 *
 * Order items already copy their name and price at capture. These columns
 * extend that to everything else a receipt has to survive: the restaurant and
 * branch the customer chose, and the address they gave. A branch renamed next
 * month, a restaurant that changes hands, an address the customer edits or
 * deletes - none of those may rewrite what somebody was charged for, and a
 * join to the live rows would let all three.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('restaurant_name')->nullable()->after('branch_id');
            $table->string('branch_name')->nullable()->after('restaurant_name');

            // The delivery address as given, including the instructions and
            // coordinates the driver was sent to - not a pointer to a row the
            // customer may later change.
            $table->jsonb('address_snapshot')->nullable()->after('customer_address_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['restaurant_name', 'branch_name', 'address_snapshot']);
        });
    }
};
