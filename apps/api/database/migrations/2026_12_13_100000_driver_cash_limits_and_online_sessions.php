<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Driver cash limit and online time (enterprise gaps B2).
 *
 * cities.cash_limit_minor: the most cash a driver of this city may hold for
 * TastyLife and still be offered orders paid in cash, in the city's currency
 * (minor units). Null follows the platform setting
 * (config dispatch.cash_limit.limit_minor); no setting at all means no limit.
 * cities.cash_warning_minor: from this amount the driver is warned to hand
 * cash in, before the limit stops cash orders. Null: a share of the limit.
 * cities.cash_hand_in_note: where and how drivers of this city hand cash in,
 * shown in the driver app.
 *
 * driver_online_sessions: one row per stretch a driver was online, written
 * when they go online and closed when they go offline, sign out, are taken
 * off the road, or their app goes silent. "Online time today" is added up
 * from these rows. At most one open row per driver (a partial unique index).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table cities add column if not exists cash_limit_minor bigint null');
        DB::statement('alter table cities add column if not exists cash_warning_minor bigint null');
        DB::statement('alter table cities add column if not exists cash_hand_in_note varchar(500) null');

        // Checked without scanning the table under a lock, then validated.
        DB::statement('alter table cities drop constraint if exists cities_cash_limit_positive');
        DB::statement('alter table cities add constraint cities_cash_limit_positive check (cash_limit_minor is null or cash_limit_minor > 0) not valid');
        DB::statement('alter table cities validate constraint cities_cash_limit_positive');
        DB::statement('alter table cities drop constraint if exists cities_cash_warning_below_limit');
        DB::statement('alter table cities add constraint cities_cash_warning_below_limit check (cash_warning_minor is null or (cash_warning_minor > 0 and (cash_limit_minor is null or cash_warning_minor <= cash_limit_minor))) not valid');
        DB::statement('alter table cities validate constraint cities_cash_warning_below_limit');

        if (! Schema::hasTable('driver_online_sessions')) {
            Schema::create('driver_online_sessions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
                $table->timestampTz('started_at');
                $table->timestampTz('ended_at')->nullable();
                // went_offline | signed_out | silent | taken_offline
                $table->string('end_reason', 24)->nullable();
                $table->timestampsTz();

                // "Online time today" for one driver: their sessions by start.
                $table->index(['driver_id', 'started_at']);
            });

            DB::statement('create unique index driver_online_sessions_one_open on driver_online_sessions (driver_id) where ended_at is null');
            DB::statement('alter table driver_online_sessions add constraint driver_online_sessions_ends_after_start check (ended_at is null or ended_at >= started_at)');
        }
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('driver_online_sessions');

        Schema::dropIfExists('driver_online_sessions');
        DB::statement('alter table cities drop constraint if exists cities_cash_warning_below_limit');
        DB::statement('alter table cities drop constraint if exists cities_cash_limit_positive');
        DB::statement('alter table cities drop column if exists cash_hand_in_note');
        DB::statement('alter table cities drop column if exists cash_warning_minor');
        DB::statement('alter table cities drop column if exists cash_limit_minor');
    }
};
