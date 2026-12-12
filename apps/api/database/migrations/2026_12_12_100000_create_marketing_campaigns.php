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
 * Marketing campaigns and customer segments (close-out: marketing and push).
 *
 * Owned by the Notifications module, beside broadcasts: a campaign is a
 * message to many customers with more control - who exactly (a segment built
 * from rules), when (now, later, every day or week, or when something
 * happens: a bag left behind, a first order, a customer gone quiet, a
 * birthday), quiet hours in the customer's own time zone, a weekly limit per
 * customer, A/B variants, and what happened afterwards (sent, delivered,
 * opened, ordered within 24 hours).
 *
 * - marketing_segments: a saved set of rules (city, last order, number of
 *   orders, spend, favourite cuisine, app language, phone platform, never
 *   ordered, gone quiet for N days, points tier).
 * - marketing_campaigns: what to send and when.
 * - marketing_variants: the text of each A/B variant, in English and French,
 *   and its share of the audience.
 * - marketing_runs: one sending of a campaign to its audience (a recurring
 *   campaign has one per day or week), sent in batches like broadcasts.
 * - marketing_messages: one row per customer per run (or per trigger): what
 *   happened to it. The row's public_id is the push notification's id, so a
 *   result from the push service finds it.
 * - marketing_test_recipients: the staff accounts a test send may go to. A
 *   test never goes to an ordinary customer.
 *
 * No foreign keys to users or customers: they belong to other modules and the
 * cross-module foreign-key ratchet only shrinks (CrossModuleForeignKeysTest).
 *
 * customers.birthday (optional, for the birthday message) and
 * customers.notify_offers_changed_at (when marketing consent last changed)
 * are new nullable columns: instant on a live table.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['admin.marketing.manage'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }
        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()?->givePermissionTo(self::PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::table('customers', function (Blueprint $table): void {
            $table->date('birthday')->nullable();
            $table->timestampTz('notify_offers_changed_at')->nullable();
        });

        Schema::create('marketing_segments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name', 80);
            $table->jsonb('rules')->default('{}');
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('updated_by')->nullable()->index();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('marketing_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name', 120);
            // one_off | recurring | automated
            $table->string('type', 16);
            // automated only: abandoned_bag | first_order | win_back | birthday
            $table->string('trigger', 24)->nullable();
            // Minutes after a bag was left, or days without an order.
            $table->unsignedInteger('trigger_delay')->nullable();
            // Null: every customer who agreed to offers.
            $table->foreignId('segment_id')->nullable()->index()->constrained('marketing_segments')->restrictOnDelete();
            $table->boolean('channel_push')->default(true);
            $table->boolean('channel_inbox')->default(true);
            // Off unless asked for, and only when SMS is set up.
            $table->boolean('channel_sms')->default(false);
            $table->string('image_url', 500)->nullable();
            // restaurant | dish | offer | screen
            $table->string('deep_link_type', 16)->nullable();
            $table->string('deep_link_target', 120)->nullable();
            // draft | scheduled | running | paused | completed | cancelled
            $table->string('status', 16)->default('draft');
            // When the first (or only) sending starts.
            $table->timestampTz('send_at')->nullable();
            // recurring only: daily | weekly
            $table->string('recurrence', 16)->nullable();
            $table->timestampTz('recurrence_ends_at')->nullable();
            $table->timestampTz('next_run_at')->nullable();
            // Minutes after midnight, in the customer's time zone.
            $table->boolean('respect_quiet_hours')->default(true);
            $table->unsignedSmallInteger('quiet_start')->default(21 * 60);
            $table->unsignedSmallInteger('quiet_end')->default(8 * 60);
            // Marketing messages a customer may get in seven days, counting this one.
            $table->unsignedSmallInteger('frequency_cap')->default(3);
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('updated_by')->nullable()->index();
            $table->unsignedBigInteger('launched_by')->nullable()->index();
            $table->timestampTz('launched_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'next_run_at']);
        });
        DB::statement("alter table marketing_campaigns add constraint marketing_campaigns_type_known check (type in ('one_off', 'recurring', 'automated'))");
        DB::statement("alter table marketing_campaigns add constraint marketing_campaigns_status_known check (status in ('draft', 'scheduled', 'running', 'paused', 'completed', 'cancelled'))");
        DB::statement("alter table marketing_campaigns add constraint marketing_campaigns_trigger_known check ((type = 'automated') = (trigger is not null) and (trigger is null or trigger in ('abandoned_bag', 'first_order', 'win_back', 'birthday')))");
        DB::statement("alter table marketing_campaigns add constraint marketing_campaigns_recurrence_known check ((type = 'recurring') = (recurrence is not null) and (recurrence is null or recurrence in ('daily', 'weekly')))");
        DB::statement("alter table marketing_campaigns add constraint marketing_campaigns_link_known check (deep_link_type is null or deep_link_type in ('restaurant', 'dish', 'offer', 'screen'))");
        DB::statement('alter table marketing_campaigns add constraint marketing_campaigns_quiet_hours check (quiet_start < 1440 and quiet_end < 1440)');
        DB::statement('alter table marketing_campaigns add constraint marketing_campaigns_cap check (frequency_cap between 1 and 21)');
        DB::statement('alter table marketing_campaigns add constraint marketing_campaigns_some_channel check (channel_push or channel_inbox or channel_sms)');

        Schema::create('marketing_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('marketing_campaigns')->cascadeOnDelete();
            $table->char('code', 1);
            $table->unsignedSmallInteger('split_percent');
            $table->string('title_en', 80);
            $table->string('body_en', 240);
            $table->string('title_fr', 80);
            $table->string('body_fr', 240);
            $table->timestampsTz();

            $table->unique(['campaign_id', 'code']);
        });
        DB::statement("alter table marketing_variants add constraint marketing_variants_code_known check (code in ('A', 'B', 'C'))");
        DB::statement('alter table marketing_variants add constraint marketing_variants_split check (split_percent between 1 and 100)');

        Schema::create('marketing_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('campaign_id')->constrained('marketing_campaigns')->cascadeOnDelete();
            // queued | sending | sent | failed | cancelled
            $table->string('status', 16)->default('queued');
            $table->unsignedInteger('audience')->default(0);
            $table->unsignedBigInteger('cursor_user_id')->default(0);
            $table->unsignedInteger('batches_done')->default(0);
            // A resumed run is the next generation; older batches stop.
            $table->unsignedInteger('generation')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('progress_at')->nullable();
            $table->timestampsTz();

            $table->index(['campaign_id', 'created_at']);
        });
        DB::statement("alter table marketing_runs add constraint marketing_runs_status_known check (status in ('queued', 'sending', 'sent', 'failed', 'cancelled'))");

        Schema::create('marketing_messages', function (Blueprint $table): void {
            $table->id();
            // Also the push notification's id (push.results notification_id).
            $table->uuid('public_id')->unique();
            $table->foreignId('campaign_id')->constrained('marketing_campaigns')->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('marketing_runs')->cascadeOnDelete();
            // Every row, so removing a sending never scans the table.
            $table->index('run_id');
            $table->foreignId('variant_id')->constrained('marketing_variants')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            // pending | deferred (quiet hours) | sent | skipped | failed
            $table->string('status', 16)->default('pending');
            // no_consent | capped | unreachable | campaign_stopped
            $table->string('skip_reason', 24)->nullable();
            // What started it, for automated campaigns: one message per thing.
            $table->string('trigger_key', 80)->nullable();
            $table->boolean('is_test')->default(false);
            $table->string('locale', 8)->default('fr');
            $table->timestampTz('deliver_after')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->unsignedSmallInteger('phones')->default(0);
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('opened_at')->nullable();
            $table->timestampTz('sms_sent_at')->nullable();
            $table->timestampTz('created_at');

            $table->index(['campaign_id', 'status']);
            $table->index(['user_id', 'sent_at']);
            $table->index('variant_id');
        });
        DB::statement("alter table marketing_messages add constraint marketing_messages_status_known check (status in ('pending', 'deferred', 'sent', 'skipped', 'failed'))");
        // One message per customer per sending, and per thing that triggered it.
        DB::statement('create unique index marketing_messages_one_per_run on marketing_messages (run_id, user_id) where run_id is not null');
        DB::statement('create unique index marketing_messages_one_per_trigger on marketing_messages (campaign_id, user_id, trigger_key) where trigger_key is not null');
        // What the release of deferred messages reads.
        DB::statement("create index marketing_messages_deferred on marketing_messages (deliver_after) where status = 'deferred'");

        Schema::create('marketing_test_recipients', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedBigInteger('added_by')->nullable()->index();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('marketing_messages');

        Schema::dropIfExists('marketing_test_recipients');
        Schema::dropIfExists('marketing_messages');
        Schema::dropIfExists('marketing_runs');
        Schema::dropIfExists('marketing_variants');
        Schema::dropIfExists('marketing_campaigns');
        Schema::dropIfExists('marketing_segments');

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['birthday', 'notify_offers_changed_at']);
        });
        // The permission is left in place: removing it would strip it from
        // every account that holds it.
    }
};
