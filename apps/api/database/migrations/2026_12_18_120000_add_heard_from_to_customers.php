<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Where a new customer heard of TastyLife, as they chose it at sign-up
 * (admin design 2027, Growth: "Where they came from"). Optional: null when
 * they skipped the question, and for everyone who signed up before it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_registrations', function (Blueprint $table): void {
            $table->string('heard_from', 24)->nullable();
        });
        Schema::table('customers', function (Blueprint $table): void {
            $table->string('heard_from', 24)->nullable();
            $table->index(['heard_from', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropIndex(['heard_from', 'created_at']);
            $table->dropColumn('heard_from');
        });
        Schema::table('pending_registrations', function (Blueprint $table): void {
            $table->dropColumn('heard_from');
        });
    }
};
