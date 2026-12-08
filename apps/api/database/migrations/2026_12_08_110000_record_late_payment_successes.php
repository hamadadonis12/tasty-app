<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A provider confirming a payment the system had already given up on (the
 * order expired or was cancelled while the customer was approving): the
 * money moved, so it is refunded automatically and listed for operations
 * (review F11). Before, it was only flagged and had to be returned by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->timestampTz('late_succeeded_at')->nullable();
            $table->index('late_succeeded_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['late_succeeded_at']);
            $table->dropColumn('late_succeeded_at');
        });
    }
};
