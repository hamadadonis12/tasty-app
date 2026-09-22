<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('realtime_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id');
            $table->string('type')->index();

            /*
             * One row per audience.
             *
             * An event that concerns a driver and a restaurant is written
             * twice rather than once with a list, so "which events may this
             * account see" is an indexed equality match instead of a search
             * inside a JSON column. Delivery of someone else's event is then a
             * query that cannot return it, rather than a filter that could be
             * forgotten.
             */
            $table->string('audience_type'); // user | driver | restaurant | branch
            $table->unsignedBigInteger('audience_id');

            /*
             * Notification, not state.
             *
             * Payloads carry identifiers and a stage, never the resource
             * itself. Clients refetch the authoritative record when they see
             * one, so a missed or replayed event cannot leave a surface
             * showing something that is no longer true - and so an event
             * cannot become a second, unguarded route to data the API would
             * otherwise scope.
             */
            $table->jsonb('payload');

            $table->timestamp('created_at');

            $table->index(['audience_type', 'audience_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('realtime_events');
    }
};
