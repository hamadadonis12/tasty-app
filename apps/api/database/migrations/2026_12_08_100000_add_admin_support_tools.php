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
 * Support tools for the admin console (tracker G-129, G-127/#51, G-82/G-74).
 *
 * - Three permissions: giving a customer goodwill points, downloading lists
 *   as files, and sending a message to many people at once. Each is a
 *   bigger step than looking, so each is its own permission. Created here
 *   rather than left to the seeder, so a deploy that only migrates cannot
 *   leave the new pages answering 500. Administrators get all three.
 * - "goodwill" as a loyalty ledger reason, so a gift from support is told
 *   apart from a correction ("adjustment") and never counts towards a tier.
 * - Messages to many people (broadcasts) and the link from each inbox entry
 *   to the message it came from. The link is unique per person, which is
 *   what makes a retried batch safe: nobody gets the same message twice.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['admin.customer.credit', 'admin.data.export', 'admin.broadcast.send'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()
            ?->givePermissionTo(self::PERMISSIONS);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::statement('alter table loyalty_entries drop constraint if exists loyalty_entries_reason_known');
        DB::statement("alter table loyalty_entries add constraint loyalty_entries_reason_known check (reason in ('earned', 'redeemed', 'reversed', 'adjustment', 'bonus', 'referral', 'goodwill')) not valid");
        // The thirty-day goodwill cap is read per customer.
        DB::statement("create index loyalty_entries_goodwill_by_customer on loyalty_entries (customer_id, occurred_at) where reason = 'goodwill'");

        Schema::create('broadcasts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // customers | drivers
            $table->string('audience', 16);
            // offers (only customers who asked for offers) | service (everyone in the audience)
            $table->string('kind', 16);
            // A Platform table, so a key is allowed; null means every city.
            $table->foreignId('city_id')->nullable()->index()->constrained('cities')->restrictOnDelete();
            $table->string('title_en', 80);
            $table->string('body_en', 240);
            $table->string('title_fr', 80);
            $table->string('body_fr', 240);
            // queued | sending | sent | failed
            $table->string('status', 16)->default('queued');
            // The people the preview counted when it was sent.
            $table->unsignedInteger('expected_recipients')->default(0);
            // Written as batches finish.
            $table->unsignedInteger('recipients')->default(0);
            $table->unsignedInteger('phones')->default(0);
            $table->unsignedInteger('batches_done')->default(0);
            // The last person reached: the next batch starts after it.
            $table->unsignedBigInteger('cursor_user_id')->default(0);
            /*
             * The administrator who sent it. No foreign key: users belong to
             * Identity and the foreign-key ratchet only shrinks
             * (CrossModuleForeignKeysTest); the audit log names them too.
             */
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index(['audience', 'created_at']);
        });
        DB::statement("alter table broadcasts add constraint broadcasts_audience_known check (audience in ('customers', 'drivers'))");
        DB::statement("alter table broadcasts add constraint broadcasts_kind_known check (kind in ('offers', 'service'))");
        DB::statement("alter table broadcasts add constraint broadcasts_status_known check (status in ('queued', 'sending', 'sent', 'failed'))");

        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->foreignId('broadcast_id')->nullable()->constrained('broadcasts')->cascadeOnDelete();
            $table->unique(['broadcast_id', 'user_id']);
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('broadcasts');

        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->dropUnique(['broadcast_id', 'user_id']);
            $table->dropConstrainedForeignId('broadcast_id');
        });
        Schema::dropIfExists('broadcasts');

        DB::statement('drop index if exists loyalty_entries_goodwill_by_customer');
        // Left with "goodwill" allowed: rows that use it may exist.
        // Permissions are left in place: removing one would strip it from
        // every account that holds it.
    }
};
