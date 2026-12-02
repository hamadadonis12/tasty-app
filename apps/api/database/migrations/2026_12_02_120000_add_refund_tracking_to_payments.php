<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A paid order that is cancelled owes the customer their money back
 * (audit NF-022). Until a provider refund API is connected, the payment is
 * flagged so operations can see and settle every one; nothing is lost in a
 * log line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->timestampTz('refund_required_at')->nullable();
            $table->index('refund_required_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['refund_required_at']);
            $table->dropColumn('refund_required_at');
        });
    }
};
