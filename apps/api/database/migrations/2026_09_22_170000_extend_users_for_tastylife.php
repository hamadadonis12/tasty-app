<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // External identifier. Sequential integers are never exposed by the
            // API - a caller who can see /admin/drivers/41 must not be able to
            // guess 42.
            $table->uuid('public_id')->nullable()->unique()->after('id');

            // Drivers sign in by phone, portal users by email. Both are unique
            // where present; PostgreSQL treats NULLs as distinct, so accounts
            // without one do not collide.
            $table->string('phone')->nullable()->unique()->after('email');

            // Suspension is checked on every authenticated request, not only at
            // login, so a live session cannot outlive the decision.
            $table->timestamp('suspended_at')->nullable()->after('remember_token');
            $table->string('suspended_reason')->nullable()->after('suspended_at');
            $table->foreignId('suspended_by')->nullable()->after('suspended_reason')
                ->constrained('users')->nullOnDelete();

            $table->timestamp('last_login_at')->nullable()->after('suspended_by');

            $table->index('suspended_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('suspended_by');
            $table->dropColumn([
                'public_id', 'phone', 'suspended_at', 'suspended_reason', 'last_login_at',
            ]);
        });
    }
};
