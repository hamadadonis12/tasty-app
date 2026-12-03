<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Restaurant onboarding (audit G-120).
 *
 * A restaurant could only join through a developer. Now a restaurant applies
 * on a public form, an administrator reviews it, and approving it creates
 * the restaurant (pending) and invites its owner, who works through a setup
 * checklist - profile, first branch, hours, menu - before an administrator
 * switches it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_applications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('restaurant_name', 120);
            $table->string('contact_name', 120);
            $table->string('email', 190);
            $table->string('phone', 32);
            $table->string('city', 120);
            $table->string('address', 255);
            $table->string('cuisine', 120)->nullable();
            $table->unsignedSmallInteger('branch_count')->default(1);
            $table->text('message')->nullable();
            // submitted -> approved | rejected
            $table->string('status', 16)->default('submitted');
            $table->string('decision_reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->timestampsTz();

            $table->index(['status', 'created_at']);
            $table->index('decided_by');
            $table->index('restaurant_id');
        });

        DB::statement("alter table restaurant_applications add constraint restaurant_applications_status_known check (status in ('submitted', 'approved', 'rejected'))");

        Schema::table('restaurants', function (Blueprint $table): void {
            $table->string('cuisine', 120)->nullable();
            // The owner says the checklist is done and asks to go live.
            $table->timestampTz('setup_submitted_at')->nullable();
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('restaurant_applications');

        Schema::table('restaurants', function (Blueprint $table): void {
            $table->dropColumn(['cuisine', 'setup_submitted_at']);
        });
        Schema::dropIfExists('restaurant_applications');
    }
};
