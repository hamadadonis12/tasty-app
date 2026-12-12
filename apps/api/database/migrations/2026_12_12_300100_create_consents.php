<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Consent records (close-out A6; DRC Digital Code, law 23-010).
 *
 * One row each time a person gives or withdraws consent for one purpose:
 * marketing by push, SMS or email, analytics, location in the background,
 * personalised ads. Rows are never changed, so the table is the proof of
 * what was agreed, in which wording (`version`), where (`source`) and when.
 * The latest row for a person and purpose carries `is_current`; a partial
 * unique index keeps it to one.
 *
 * Erased with the account (customer deletion, and a daily sweep for any
 * account marked deleted). `user_id` has no foreign key: Identity owns
 * users (docs/architecture/service-boundaries.md). New, empty table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            // Which side of TastyLife the person was on: customer, driver, owner.
            $table->string('subject', 20);
            $table->string('purpose', 40);
            // The version of the wording the person was shown.
            $table->string('version', 20);
            $table->boolean('given');
            // Set on the row that gives consent, or the one that withdraws it.
            $table->timestampTz('given_at')->nullable();
            $table->timestampTz('withdrawn_at')->nullable();
            // Where: app settings, first launch, after the first order, portal...
            $table->string('source', 40);
            $table->boolean('is_current')->default(true);
            $table->string('ip_address', 45)->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'purpose']);
        });

        DB::statement("alter table consents add constraint consents_subject check (subject in ('customer', 'driver', 'owner'))");
        DB::statement("alter table consents add constraint consents_purpose check (purpose in ('marketing_push', 'marketing_sms', 'marketing_email', 'analytics', 'location_background', 'personalised_ads'))");
        DB::statement('alter table consents add constraint consents_given_or_withdrawn check ((given and given_at is not null and withdrawn_at is null) or (not given and withdrawn_at is not null and given_at is null))');
        DB::statement('create unique index consents_one_current on consents (user_id, purpose) where is_current');
        // The campaign filter: everyone who agrees to a purpose now.
        DB::statement('create index consents_allowing on consents (purpose, user_id) where is_current and given');
    }

    public function down(): void
    {
        Schema::dropIfExists('consents');
    }
};
