<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The "Emails sent" log (staging report, finding 1).
 *
 * Staging sent no email and nobody could tell: the owner's invitation was
 * written to the server log and the console said nothing. Every email the
 * platform tries to send now leaves one row here, with the outcome:
 *
 *   sent           handed to the mail service
 *   not_delivered  no mail service is set up ("log" mailer): written to the
 *                  server log only, nobody received it
 *   not_sent       refused before sending (no mail service on a live server)
 *   failed         the mail service refused it or could not be reached
 *
 * The address is kept masked ("d•••@example.cd"), as the console's lists
 * show it, plus a keyed fingerprint so a search for one full address finds
 * its rows without the address being stored. Kept 90 days (model:prune).
 *
 * Owned by Platform (Monitoring). A new, empty table: safe on a live database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sent_emails', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('recipient_masked', 200);
            $table->string('recipient_hash', 64);
            // Which email: "AccountInvitation", "PasswordResetLink", ...
            $table->string('kind', 80);
            $table->string('subject', 255);
            $table->string('status', 16);
            $table->string('mailer', 40)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestampTz('created_at');
        });

        DB::statement("alter table sent_emails add constraint sent_emails_status check (status in ('sent', 'not_delivered', 'not_sent', 'failed'))");
        DB::statement('create index sent_emails_created_at on sent_emails (created_at)');
        DB::statement('create index sent_emails_recipient on sent_emails (recipient_hash, created_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sent_emails');
    }
};
