<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Partner API and webhooks (tracker G-126, #58).
 *
 * - partner_apps: a partner (a POS, an accounting tool, a restaurant's own
 *   system), what it may read (scopes) and for which restaurants - or the
 *   whole platform.
 * - partner_api_keys: keys shown once and stored as a SHA-256 hash, looked up
 *   by a short public prefix; rotated and revoked from the console.
 * - partner_webhook_endpoints: https URLs and the event types each wants; the
 *   signing secret is stored encrypted (it has to be read back to sign).
 * - partner_webhook_deliveries: one row per event per endpoint, with its
 *   attempts, so the console can show what was sent and what came back.
 * - outbox_messages.webhooks_at: when the webhook worker took the event, so
 *   it reads the outbox once, in step with the Kafka relay but apart from it.
 *
 * No foreign keys to restaurants or users: keys across module lines are what
 * a later database split has to cut (tracker N-09).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_apps', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->jsonb('scopes');
            // Every restaurant, now and later. Otherwise only those listed.
            $table->boolean('platform_wide')->default(false);
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();
        });

        Schema::create('partner_app_restaurants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_app_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('restaurant_id');
            $table->timestampsTz();

            $table->unique(['partner_app_id', 'restaurant_id']);
            $table->index('restaurant_id');
        });

        Schema::create('partner_api_keys', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('partner_app_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            // The public part of the key, used to find it: tlp_<prefix>_<secret>.
            $table->string('prefix', 16)->unique();
            // SHA-256 of the whole key. The key itself is never stored.
            $table->char('key_hash', 64);
            $table->char('last_four', 4);
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->index('partner_app_id');
        });

        Schema::create('partner_webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('partner_app_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->jsonb('event_types');
            // Encrypted with the application key; shown once when created or rotated.
            $table->text('secret');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestampTz('disabled_at')->nullable();
            $table->string('disabled_reason', 500)->nullable();
            $table->timestampTz('last_success_at')->nullable();
            $table->timestampTz('last_failure_at')->nullable();
            $table->timestampsTz();

            $table->index('partner_app_id');
        });

        Schema::create('partner_webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('partner_webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id');
            $table->string('event_type', 64);
            $table->jsonb('payload');
            // pending | succeeded | failed (will retry) | dead (gave up)
            $table->string('status', 12)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->unsignedInteger('last_duration_ms')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();

            // One delivery per event per endpoint, however often the outbox is read.
            $table->unique(['partner_webhook_endpoint_id', 'event_id']);
            $table->index(['status', 'next_attempt_at']);
        });

        DB::statement("alter table partner_webhook_deliveries add constraint partner_webhook_deliveries_status check (status in ('pending', 'succeeded', 'failed', 'dead'))");

        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->timestampTz('webhooks_at')->nullable();
        });

        DB::statement('create index outbox_messages_webhooks_waiting on outbox_messages (id) where webhooks_at is null');

        // Who may manage partners: administrators, and accounts granted it.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('admin.partner.manage', 'web');
        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()
            ?->givePermissionTo('admin.partner.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('partner_apps', 'partner_webhook_deliveries');

        DB::statement('drop index if exists outbox_messages_webhooks_waiting');
        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->dropColumn('webhooks_at');
        });
        Schema::dropIfExists('partner_webhook_deliveries');
        Schema::dropIfExists('partner_webhook_endpoints');
        Schema::dropIfExists('partner_api_keys');
        Schema::dropIfExists('partner_app_restaurants');
        Schema::dropIfExists('partner_apps');
    }
};
