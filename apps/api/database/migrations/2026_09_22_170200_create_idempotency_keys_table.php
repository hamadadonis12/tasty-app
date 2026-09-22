<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('key');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('endpoint');

            // Hash of the request body. Replaying a key with a different body is
            // a client bug, not a retry, and is rejected rather than served the
            // earlier response.
            $table->string('request_hash', 64);

            $table->unsignedSmallInteger('response_status')->nullable();
            $table->jsonb('response_body')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // Scoped per user: two drivers may legitimately generate the same
            // key, and one must not receive the other's response.
            $table->unique(['key', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
