<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurant operations (docs/product/restaurant-ops-research.md):
 *
 * - opening hours per channel: a branch_hours row is for all orders, or for
 *   delivery or pickup only. A channel with no rows of its own follows the
 *   rows for all orders, so every existing schedule keeps working;
 * - special days: a date with its own hours, or closed all day;
 * - closures say whether they are a pause from the busy controls and how
 *   they ended (by themselves, or by someone);
 * - busy mode remembers when it started, for the portal's countdown;
 * - automatic acceptance per branch, with an administrator's override, and
 *   on the order the moment it was accepted automatically and the
 *   preparation time it was accepted with.
 *
 * Added columns have constant defaults or are nullable, so no table is
 * rewritten. Checks are added NOT VALID and validated after, so the
 * validation does not block writes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_hours', function (Blueprint $table): void {
            // all | delivery | pickup
            $table->string('channel', 16)->default('all');
        });
        DB::statement("alter table branch_hours add constraint branch_hours_channel check (channel in ('all', 'delivery', 'pickup')) not valid");
        DB::statement('alter table branch_hours validate constraint branch_hours_channel');

        Schema::create('branch_special_days', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            // The branch's own calendar date.
            $table->date('date');
            $table->string('channel', 16)->default('all');
            // Closed all day; otherwise opens_at and closes_at are one slot
            // (several rows for several slots).
            $table->boolean('closed')->default(false);
            $table->time('opens_at')->nullable();
            $table->time('closes_at')->nullable();
            $table->string('note', 160)->nullable();
            // Who set it; the id only - accounts belong to another module.
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['branch_id', 'date']);
            $table->index('created_by');
        });
        DB::statement("alter table branch_special_days add constraint branch_special_days_channel check (channel in ('all', 'delivery', 'pickup'))");
        DB::statement('alter table branch_special_days add constraint branch_special_days_slot check (closed or (opens_at is not null and closes_at is not null and opens_at <> closes_at))');

        Schema::table('branch_closures', function (Blueprint $table): void {
            // closure | pause (a pause comes from the busy controls)
            $table->string('kind', 16)->default('closure');
            // expired (reached its end by itself) | reopened (someone ended it)
            $table->string('ended_reason', 16)->nullable();
        });
        DB::statement("alter table branch_closures add constraint branch_closures_kind check (kind in ('closure', 'pause')) not valid");
        DB::statement('alter table branch_closures validate constraint branch_closures_kind');

        Schema::table('branches', function (Blueprint $table): void {
            $table->timestampTz('busy_started_at')->nullable();
            $table->boolean('auto_accept')->default(false);
            $table->jsonb('auto_accept_channels')->default('["delivery","pickup"]');
            $table->unsignedSmallInteger('auto_accept_preparation_minutes')->nullable();
            // on | off, set by an administrator; null leaves it to the owner.
            $table->string('auto_accept_override', 8)->nullable();
            $table->string('auto_accept_override_note', 255)->nullable();
        });
        DB::statement("alter table branches add constraint branches_auto_accept_override check (auto_accept_override is null or auto_accept_override in ('on', 'off')) not valid");
        DB::statement('alter table branches validate constraint branches_auto_accept_override');

        Schema::table('orders', function (Blueprint $table): void {
            $table->timestampTz('auto_accepted_at')->nullable();
            $table->unsignedSmallInteger('preparation_minutes')->nullable();
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('branch_special_days');

        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['auto_accepted_at', 'preparation_minutes']));
        DB::statement('alter table branches drop constraint if exists branches_auto_accept_override');
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn([
            'busy_started_at', 'auto_accept', 'auto_accept_channels', 'auto_accept_preparation_minutes',
            'auto_accept_override', 'auto_accept_override_note',
        ]));
        DB::statement('alter table branch_closures drop constraint if exists branch_closures_kind');
        Schema::table('branch_closures', fn (Blueprint $t) => $t->dropColumn(['kind', 'ended_reason']));
        Schema::dropIfExists('branch_special_days');
        // Rows for one channel only would become rows for all orders.
        DB::table('branch_hours')->where('channel', '<>', 'all')->delete();
        DB::statement('alter table branch_hours drop constraint if exists branch_hours_channel');
        Schema::table('branch_hours', fn (Blueprint $t) => $t->dropColumn('channel'));
    }
};
