<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Driver documents expire (audit G-121).
 *
 * A licence or insurance approved once stayed valid for ever, so a driver
 * with an expired licence kept being sent orders. Documents now carry an
 * expiry date; the driver is reminded before it, and taken out of dispatch
 * when a required one runs out until a renewal is approved.
 *
 * expiry_notices remembers which reminders were sent, so the daily check
 * reminds once per step rather than every day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_documents', function (Blueprint $table): void {
            $table->date('expires_on')->nullable();
            $table->index(['status', 'expires_on']);
        });

        Schema::create('driver_document_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_document_id')->constrained()->cascadeOnDelete();
            // 'days_30', 'days_7', 'days_1' or 'expired'.
            $table->string('notice', 16);
            $table->timestampTz('sent_at');

            $table->unique(['driver_document_id', 'notice']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_document_notices');
        Schema::table('driver_documents', function (Blueprint $table): void {
            $table->dropIndex(['status', 'expires_on']);
            $table->dropColumn('expires_on');
        });
    }
};
