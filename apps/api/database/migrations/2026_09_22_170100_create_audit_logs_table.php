<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();

            // Nullable so a system action (an offer expiring, a promotion
            // starting) is still auditable. actor_role is denormalised because
            // the audit trail must stay readable after a role is revoked.
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_role')->nullable();

            $table->string('action')->index();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();

            // Mandatory for interventions the brief requires a reason for:
            // KYC decisions, restaurant status changes, delivery cancellation
            // and reassignment. Enforced by the services that write them.
            $table->text('reason')->nullable();

            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['actor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
