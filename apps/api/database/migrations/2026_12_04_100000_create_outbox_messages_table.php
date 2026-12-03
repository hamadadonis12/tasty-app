<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The transactional outbox (audits G-87, G-181).
 *
 * A domain event - an order placed, a delivery picked up, a driver approved -
 * is written here in the same database transaction as the change it
 * describes. If the change rolls back, so does the event; if it commits, the
 * event is kept until `php artisan outbox:relay` has published it to Kafka.
 * Nothing is lost when Kafka is down, and nothing is announced that did not
 * happen.
 *
 * partition_key is the Kafka key (one order, one delivery, one driver). The
 * relay publishes a key's events strictly in id order and never lets a later
 * one overtake an earlier one that is waiting to be retried.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('topic', 128);
            $table->string('type', 64);
            $table->string('partition_key', 128);
            $table->jsonb('payload');
            $table->jsonb('headers')->default('{}');
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('available_at');
            $table->timestampTz('published_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('created_at');
        });

        DB::statement("alter table outbox_messages add constraint outbox_messages_status_check check (status in ('pending', 'published', 'dead'))");

        // What the relay reads: the oldest waiting rows, and per key the one
        // that blocks the rest. Small, because published rows are not in it.
        DB::statement("create index outbox_messages_pending_idx on outbox_messages (id) where status = 'pending'");
        DB::statement("create index outbox_messages_pending_key_idx on outbox_messages (partition_key, id) where status = 'pending'");
        // Pruning published rows by age.
        DB::statement("create index outbox_messages_published_idx on outbox_messages (published_at) where status = 'published'");
    }

    public function down(): void
    {
        // Never deletes records to undo a schema change (audit NF-049).
        RefuseToDropData::unlessEmpty('outbox_messages');

        Schema::dropIfExists('outbox_messages');
    }
};
