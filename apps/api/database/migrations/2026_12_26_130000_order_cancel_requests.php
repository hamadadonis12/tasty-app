<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A cancel and refund above the support limit, waiting for a second
 * administrator with the finance permission (portal redesign, Dec 2026:
 * "a second admin approves. It goes to the Refunds page").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_cancel_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // Ids without keys: orders and users belong to other modules,
            // which check them (CrossModuleForeignKeysTest).
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('requested_by')->index();
            $table->string('reason_code', 32);
            $table->string('who_pays', 16);
            $table->string('note', 500);
            $table->bigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('decided_by')->nullable()->index();
            $table->timestampTz('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });

        DB::statement("ALTER TABLE order_cancel_requests ADD CONSTRAINT order_cancel_requests_status CHECK (status IN ('pending', 'approved', 'rejected'))");
        DB::statement("ALTER TABLE order_cancel_requests ADD CONSTRAINT order_cancel_requests_who_pays CHECK (who_pays IN ('tastylife', 'restaurant', 'driver'))");
        // One waiting request per order.
        DB::statement("CREATE UNIQUE INDEX order_cancel_requests_one_pending ON order_cancel_requests (order_id) WHERE status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('order_cancel_requests');
    }
};
