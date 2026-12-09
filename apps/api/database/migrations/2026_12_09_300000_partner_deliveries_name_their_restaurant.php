<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Each partner webhook delivery remembers the restaurant its event is about
 * (review of PR #60), so the sender can check again, before every try, that
 * the partner app may still see that restaurant: one taken off an app stops
 * its queued and retried deliveries at once, not after the retries run out.
 *
 * No foreign key: restaurants belong to another module (tracker N-09).
 * Deliveries still waiting are filled in from their order; the history is
 * left as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_webhook_deliveries', function (Blueprint $table): void {
            $table->unsignedBigInteger('restaurant_id')->nullable();
        });

        DB::statement("
            update partner_webhook_deliveries d
               set restaurant_id = b.restaurant_id
              from orders o
              join branches b on b.id = o.branch_id
             where d.status in ('pending', 'failed')
               and o.public_id::text = d.payload->'data'->>'order_id'
        ");
    }

    public function down(): void
    {
        Schema::table('partner_webhook_deliveries', function (Blueprint $table): void {
            $table->dropColumn('restaurant_id');
        });
    }
};
