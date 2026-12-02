<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A driver stuck at the door - a locked or missing code - can ask operations
 * for help, and the console shows who is waiting (audit NF-102).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->timestampTz('help_requested_at')->nullable();
            $table->string('help_reason', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->dropColumn(['help_requested_at', 'help_reason']);
        });
    }
};
