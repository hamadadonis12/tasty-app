<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The public status page (enterprise gaps A8; docs/ops/status-page.md).
 *
 * - status_alerts: the alerts Alertmanager sends us, one row per alert
 *   (its fingerprint), kept up to date as they fire and resolve. Only alerts
 *   that belong to a public component (API, ordering, payments,
 *   notifications) are kept; disk space and backups are nobody's business
 *   outside the team.
 * - status_incidents and status_incident_updates: the notes administrators
 *   write for customers, in English and French.
 *
 * New, empty tables: nothing here locks a table in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('status_alerts', function (Blueprint $table): void {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('alertname', 120);
            $table->string('component', 32);
            $table->string('severity', 16)->nullable();
            // firing | resolved
            $table->string('state', 8);
            $table->string('summary', 500)->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampsTz();

            $table->index(['state', 'component']);
        });

        DB::statement("alter table status_alerts add constraint status_alerts_state check (state in ('firing', 'resolved'))");

        Schema::create('status_incidents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('title_en', 160);
            $table->string('title_fr', 160);
            // minor | major | maintenance
            $table->string('impact', 12);
            // investigating | identified | monitoring | resolved
            $table->string('status', 13);
            // The components it touches, e.g. ["ordering", "payments"].
            $table->jsonb('components');
            // The person's users.id, kept without a foreign key (Identity owns users).
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'created_at']);
            $table->index('created_by');
        });

        DB::statement("alter table status_incidents add constraint status_incidents_impact check (impact in ('minor', 'major', 'maintenance'))");
        DB::statement("alter table status_incidents add constraint status_incidents_status check (status in ('investigating', 'identified', 'monitoring', 'resolved'))");

        Schema::create('status_incident_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('status_incident_id')->constrained()->cascadeOnDelete();
            $table->string('status', 13);
            $table->text('body_en');
            $table->text('body_fr');
            // The person's users.id, kept without a foreign key (Identity owns users).
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->index('status_incident_id');
            $table->index('created_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('status_incident_updates');
        Schema::dropIfExists('status_incidents');
        Schema::dropIfExists('status_alerts');
    }
};
