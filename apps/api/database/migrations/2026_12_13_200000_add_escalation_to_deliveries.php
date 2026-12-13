<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deliveries that need a person (staging report R1, P3 and bug 6).
 *
 * escalated_at: when the system handed the delivery to operations because
 * nobody took it, or it stopped moving. escalation_reason: why, as a short
 * code (no_driver, stuck, stuck_with_food). Cleared when the delivery moves
 * again. Both nullable with no default: adding them does not rewrite the
 * table on a live database.
 *
 * completed_by_operations: true when an administrator marked the delivery
 * delivered (report R5); the reason is in the audit trail and the delivery's
 * history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->timestampTz('escalated_at')->nullable();
            $table->string('escalation_reason', 40)->nullable();
            $table->boolean('completed_by_operations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', fn (Blueprint $table) => $table->dropColumn(['escalated_at', 'escalation_reason', 'completed_by_operations']));
    }
};
