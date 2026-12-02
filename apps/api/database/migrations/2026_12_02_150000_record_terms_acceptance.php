<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * When a customer accepted the terms and privacy policy, and which version
 * (audit G-116). Nothing recorded it before.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pending_registrations', 'customers'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->string('terms_version', 20)->nullable();
                $t->timestampTz('terms_accepted_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['pending_registrations', 'customers'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropColumn(['terms_version', 'terms_accepted_at']);
            });
        }
    }
};
