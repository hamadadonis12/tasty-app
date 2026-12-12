<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Drawn delivery zones and their history (enterprise gaps A4, §13).
 *
 * A zone is still served from delivery_zone_cells: "does this zone reach that
 * address" stays one indexed lookup. What is new is where the cells come
 * from. Each time an administrator saves a shape it becomes a numbered
 * version holding the drawn polygon (GeoJSON) and the H3 cells worked out
 * from it. Activating a version copies its cells into delivery_zone_cells;
 * an older version can be activated again to go back.
 *
 * status: draft (saved, not in use) | active (the one in use, at most one
 * per zone) | retired (was active before).
 *
 * A new, empty table: nothing here locks a table in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zone_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('delivery_zone_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 8)->default('draft');
            // A GeoJSON Polygon geometry, coordinates as [lng, lat].
            $table->jsonb('geometry');
            $table->unsignedSmallInteger('h3_resolution');
            // The cells a point must fall in, as 15-character hex strings.
            $table->jsonb('cells');
            $table->unsignedInteger('cell_count');
            $table->string('note', 500)->nullable();
            // The person's users.id, kept without a foreign key (Identity owns users).
            $table->unsignedBigInteger('created_by')->nullable();
            // The person's users.id, kept without a foreign key (Identity owns users).
            $table->unsignedBigInteger('activated_by')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampsTz();

            $table->unique(['delivery_zone_id', 'version']);
            $table->index('created_by');
            $table->index('activated_by');
        });

        DB::statement("alter table delivery_zone_versions add constraint delivery_zone_versions_status check (status in ('draft', 'active', 'retired'))");
        // Only one version of a zone is in use at a time.
        DB::statement("create unique index delivery_zone_versions_one_active on delivery_zone_versions (delivery_zone_id) where status = 'active'");
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zone_versions');
    }
};
