<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for foreign keys added this week without one (SchemaRulesTest):
 * a lookup or a parent's delete no longer reads the whole table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fleet_driver_invites', fn (Blueprint $t) => $t->index('driver_id'));
        Schema::table('fleet_driver_notes', fn (Blueprint $t) => $t->index('driver_id'));
        Schema::table('driver_shift_requests', fn (Blueprint $t) => $t->index('driver_shift_id'));
        Schema::table('order_chat_messages', fn (Blueprint $t) => $t->index('delivery_id'));
    }

    public function down(): void
    {
        Schema::table('fleet_driver_invites', fn (Blueprint $t) => $t->dropIndex(['driver_id']));
        Schema::table('fleet_driver_notes', fn (Blueprint $t) => $t->dropIndex(['driver_id']));
        Schema::table('driver_shift_requests', fn (Blueprint $t) => $t->dropIndex(['driver_shift_id']));
        Schema::table('order_chat_messages', fn (Blueprint $t) => $t->dropIndex(['delivery_id']));
    }
};
