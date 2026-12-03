<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Fraud and risk controls (audit G-118).
 *
 * Nothing watched for abuse beyond rate limits. A few plain rules now raise
 * flags an administrator reviews - many wrong handover codes, many
 * cancellations, a new account placing a large cash order, many accounts on
 * one phone - and, when switched on, an order with a flag waits for an
 * administrator before a driver is sent.
 *
 * platform_settings holds values administrators change without a
 * deployment, starting with the risk thresholds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 80)->unique();
            $table->jsonb('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('updated_by');
        });

        Schema::create('risk_flags', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('rule', 40);
            // customer | driver | device
            $table->string('subject_type', 16);
            $table->string('subject_key', 80);
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('details')->nullable();
            // open -> cleared | confirmed
            $table->string('status', 16)->default('open');
            $table->string('resolution_note', 500)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'created_at']);
            $table->index('customer_id');
            $table->index('driver_id');
            $table->index('order_id');
            $table->index('resolved_by');
        });

        // One open flag per rule and subject: a customer who keeps cancelling
        // has one flag that is updated, not a new one per cancellation.
        DB::statement("create unique index one_open_risk_flag on risk_flags (rule, subject_type, subject_key) where status = 'open'");
        DB::statement("alter table risk_flags add constraint risk_flags_status_known check (status in ('open', 'cleared', 'confirmed'))");

        Schema::table('orders', function (Blueprint $table): void {
            // Waiting for an administrator before dispatch.
            $table->timestampTz('risk_hold_at')->nullable();
            $table->timestampTz('risk_released_at')->nullable();
            $table->foreignId('risk_released_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index('risk_released_by');
        });

        DB::statement('create index orders_on_risk_hold on orders (risk_hold_at) where risk_hold_at is not null and risk_released_at is null');
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('risk_flags');

        DB::statement('drop index if exists orders_on_risk_hold');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('risk_released_by');
            $table->dropColumn(['risk_hold_at', 'risk_released_at']);
        });
        Schema::dropIfExists('risk_flags');
        Schema::dropIfExists('platform_settings');
    }
};
