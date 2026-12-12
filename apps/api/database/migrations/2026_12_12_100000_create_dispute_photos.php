<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Photos a customer adds to a problem report (HungerStation plan S2): the
 * missing drink, the wrong dish. Kept like proof-of-delivery photos -
 * re-encoded without metadata, encrypted on the private documents disk -
 * and deleted some time after the report is closed
 * (retention.dispute_photos_days); the row stays, with when it was removed.
 *
 * No key to users: only the person who opened the report may add one, so
 * the dispute already says who sent it (and a key to another module's table
 * is one a later database split has to drop).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispute_photos', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('dispute_id')->constrained()->cascadeOnDelete();
            // Null once the file is deleted after the retention period.
            $table->string('path', 255)->nullable();
            // Of the cleaned JPEG, before encryption.
            $table->unsignedInteger('size_bytes')->default(0);
            $table->timestampTz('removed_at')->nullable();
            $table->timestampsTz();

            $table->index(['dispute_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispute_photos');
    }
};
