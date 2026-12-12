<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Help from the order (package "After ordering", item 2;
 * docs/ops/order-help.md).
 *
 * - disputes.items: the lines of the order the problem is about and how many
 *   of each ("2 x Fries missing"), with what they cost when ordered.
 * - disputes.claimed_minor: what those lines are worth.
 * - disputes.auto_decision: what the automatic rules decided and why (each
 *   check and its answer), so support and the audit can explain it.
 * - dispute_photos: photos the customer sent, encrypted on the private disk
 *   like proof-of-delivery photos, shown only through short-lived links.
 * - loyalty_entries may now be 'compensation': points given back by an
 *   automatic resolution.
 *
 * The new disputes columns are nullable without a default: no table rewrite.
 * The loyalty constraint is added NOT VALID and then validated, so the table
 * is not locked while existing rows are checked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disputes', function (Blueprint $table): void {
            $table->jsonb('items')->nullable();
            $table->bigInteger('claimed_minor')->nullable();
            $table->jsonb('auto_decision')->nullable();
            $table->timestampTz('auto_resolved_at')->nullable();
        });

        Schema::create('dispute_photos', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('dispute_id')->constrained()->cascadeOnDelete();
            // Encrypted file on the private documents disk; null once removed.
            $table->string('path')->nullable();
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedInteger('size_bytes');
            $table->timestampTz('created_at');
            $table->timestampTz('removed_at')->nullable();

            $table->index('dispute_id');
        });

        DB::statement('alter table loyalty_entries drop constraint if exists loyalty_entries_reason_known');
        DB::statement("alter table loyalty_entries add constraint loyalty_entries_reason_known check (reason in ('earned', 'redeemed', 'reversed', 'adjustment', 'bonus', 'referral', 'goodwill', 'compensation')) not valid");
        DB::statement('alter table loyalty_entries validate constraint loyalty_entries_reason_known');
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('dispute_photos');

        if (DB::table('loyalty_entries')->where('reason', 'compensation')->exists()) {
            throw new RuntimeException('Rolling back would leave compensation points the old rule refuses. This migration refuses.');
        }

        DB::statement('alter table loyalty_entries drop constraint if exists loyalty_entries_reason_known');
        DB::statement("alter table loyalty_entries add constraint loyalty_entries_reason_known check (reason in ('earned', 'redeemed', 'reversed', 'adjustment', 'bonus', 'referral', 'goodwill')) not valid");

        Schema::dropIfExists('dispute_photos');

        Schema::table('disputes', function (Blueprint $table): void {
            $table->dropColumn(['items', 'claimed_minor', 'auto_decision', 'auto_resolved_at']);
        });
    }
};
