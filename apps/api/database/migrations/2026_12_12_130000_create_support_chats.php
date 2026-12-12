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
 * Live support chat with customers (close-out). Owned by the Support module.
 *
 * - support_chats: one conversation. It waits in the queue until someone
 *   takes it, is active while being handled, and is closed with an outcome
 *   (resolved, credit given, refund given, sent on, no reply, duplicate).
 *   Its timers: when the first answer is due, when the customer last wrote
 *   and has been waiting since, when support last answered.
 * - support_chat_messages: what each side wrote, in order. "system" lines
 *   record steps (taken, closed) in the conversation itself.
 * - support_canned_replies: ready answers in English and French.
 *
 * A customer has at most one open chat (a partial unique index): writing
 * again goes into it. No foreign keys to users or orders: they belong to
 * other modules (CrossModuleForeignKeysTest).
 *
 * Also creates the "give a payment back from a support chat" permission.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['admin.support.refund'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }
        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()?->givePermissionTo(self::PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::create('support_canned_replies', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('title', 80);
            $table->text('body_en');
            $table->text('body_fr');
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestampsTz();
        });

        Schema::create('support_chats', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('reference', 16)->unique();
            // The customer's login.
            $table->unsignedBigInteger('user_id')->index();
            // The order it is about, if any.
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->string('topic', 40)->nullable();
            $table->char('language', 2)->default('fr');
            $table->string('status', 16)->default('waiting');
            $table->unsignedBigInteger('assigned_to')->nullable()->index();
            $table->timestampTz('assigned_at')->nullable();
            $table->timestampTz('first_response_due_at');
            $table->timestampTz('first_responded_at')->nullable();
            $table->timestampTz('last_customer_message_at')->nullable();
            $table->timestampTz('last_agent_message_at')->nullable();
            // Set while a customer message has no answer yet.
            $table->timestampTz('customer_waiting_since')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('outcome_note', 500)->nullable();
            $table->timestampsTz();

            $table->index(['status', 'first_response_due_at']);
        });
        DB::statement("alter table support_chats add constraint support_chats_status_known check (status in ('waiting', 'active', 'closed'))");
        DB::statement("alter table support_chats add constraint support_chats_outcome_known check (outcome is null or outcome in ('resolved', 'credit_given', 'refund_given', 'escalated', 'no_reply', 'duplicate'))");
        DB::statement("create unique index support_chats_one_open_per_customer on support_chats (user_id) where status <> 'closed'");

        Schema::create('support_chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('support_chat_id')->constrained()->cascadeOnDelete();
            $table->string('author', 16);
            $table->unsignedBigInteger('author_user_id')->nullable();
            $table->text('body');
            $table->foreignId('support_canned_reply_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('created_at');

            $table->index(['support_chat_id', 'id']);
            $table->index('support_canned_reply_id');
        });
        DB::statement("alter table support_chat_messages add constraint support_chat_messages_author_known check (author in ('customer', 'agent', 'system'))");
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('support_chats', 'support_chat_messages');

        Schema::dropIfExists('support_chat_messages');
        Schema::dropIfExists('support_chats');
        Schema::dropIfExists('support_canned_replies');
        // The permission is left in place: removing it would strip it from
        // every account that holds it.
    }
};
