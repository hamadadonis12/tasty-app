<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * An administrator's "on for everyone" or "off for everyone" for a feature
 * flag, overriding its configured rollout. No row means the configuration
 * decides.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_overrides', function (Blueprint $table): void {
            $table->string('name', 64)->primary();
            $table->string('state', 8);
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestampsTz();

            $table->index('set_by');
        });

        DB::statement("alter table feature_overrides add constraint feature_overrides_state_check check (state in ('on', 'off'))");
    }

    public function down(): void
    {
        // Never deletes records to undo a schema change (audit NF-049).
        RefuseToDropData::unlessEmpty('feature_overrides');

        Schema::dropIfExists('feature_overrides');
    }
};
