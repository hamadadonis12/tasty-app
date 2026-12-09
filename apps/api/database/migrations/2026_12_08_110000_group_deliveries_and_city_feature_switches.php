<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Grouped deliveries (tracker G-124, #59), and feature switches per city.
 *
 * A driver on the way to a restaurant may be offered a second order from the
 * same branch (or one close by) going the same way. Each order keeps its own
 * delivery, hand-over code and tracking; the two deliveries share a group id.
 *
 * The database still decides how many deliveries a driver can hold: the old
 * "one live delivery per driver" index becomes "one live delivery per driver
 * per slot", with two slots. A normal assignment takes slot 1 and a grouped
 * one takes the free slot, so a double assignment is still impossible and a
 * third order can never be added by a race.
 *
 * feature_city_overrides lets an administrator switch a feature on or off for
 * one city (grouped deliveries starts off everywhere).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->unsignedSmallInteger('driver_slot')->default(1);
            // Shared by the deliveries carried together; null when alone.
            $table->uuid('group_id')->nullable();
            // The delivery this one was added to.
            $table->foreignId('grouped_with_delivery_id')->nullable()->constrained('deliveries')->nullOnDelete();

            $table->index('group_id');
            $table->index('grouped_with_delivery_id');
        });

        DB::statement('alter table deliveries add constraint deliveries_driver_slot check (driver_slot in (1, 2))');
        DB::statement('drop index if exists one_active_delivery_per_driver');
        DB::statement(<<<'SQL'
            create unique index one_active_delivery_per_driver_slot
            on deliveries (driver_id, driver_slot)
            where driver_id is not null
              and stage not in ('delivered', 'cancelled', 'reassigned')
        SQL);

        Schema::table('dispatch_offers', function (Blueprint $table): void {
            // An offer to add this delivery to one the driver already holds.
            $table->foreignId('grouped_with_delivery_id')->nullable()->constrained('deliveries')->nullOnDelete();
            // The estimated delay for the first customer, in minutes.
            $table->unsignedSmallInteger('group_extra_minutes')->nullable();

            $table->index('grouped_with_delivery_id');
        });

        Schema::create('feature_city_overrides', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64);
            $table->foreignId('city_id')->constrained()->cascadeOnDelete();
            $table->string('state', 3); // on | off
            // No foreign key to users (tracker N-09).
            $table->unsignedBigInteger('set_by')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['name', 'city_id']);
            $table->index('city_id');
        });

        DB::statement("alter table feature_city_overrides add constraint feature_city_overrides_state check (state in ('on', 'off'))");
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('feature_city_overrides');

        if (DB::table('deliveries')->where('driver_slot', 2)->exists()) {
            throw new RuntimeException('Rolling back would leave drivers holding two deliveries that the old index forbids. Finish or reassign the grouped deliveries first.');
        }

        Schema::dropIfExists('feature_city_overrides');

        Schema::table('dispatch_offers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('grouped_with_delivery_id');
            $table->dropColumn('group_extra_minutes');
        });

        DB::statement('drop index if exists one_active_delivery_per_driver_slot');
        DB::statement(<<<'SQL'
            create unique index one_active_delivery_per_driver
            on deliveries (driver_id)
            where driver_id is not null
              and stage not in ('delivered', 'cancelled', 'reassigned')
        SQL);
        DB::statement('alter table deliveries drop constraint if exists deliveries_driver_slot');

        Schema::table('deliveries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('grouped_with_delivery_id');
            $table->dropIndex(['group_id']);
            $table->dropColumn(['driver_slot', 'group_id']);
        });
    }
};
