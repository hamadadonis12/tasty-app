<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drivers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();

            // v1 is Tasty-managed drivers only. The column exists so a future
            // fleet-partner model does not need a migration on live rows, and
            // so eligibility can state the rule rather than assume it.
            $table->string('managed_by')->default('tastylife')->index();

            // pending | approved | rejected | suspended
            $table->string('kyc_status')->default('pending')->index();
            $table->string('kyc_reason')->nullable();
            $table->timestamp('kyc_decided_at')->nullable();
            $table->foreignId('kyc_decided_by')->nullable()->constrained('users')->nullOnDelete();

            // online | offline
            $table->string('availability')->default('offline')->index();
            $table->timestamp('last_online_at')->nullable();

            // Points at the newest driver_locations row, so eligibility is one
            // join rather than a lateral over the whole location history.
            $table->unsignedBigInteger('current_location_id')->nullable();

            // Feeds the fairness term in ranking.
            $table->timestamp('idle_since')->nullable();

            $table->timestamps();
        });

        Schema::create('driver_vehicles', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // moto | bicycle | car
            $table->string('plate')->nullable();
            $table->string('model')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['driver_id', 'active']);
        });

        Schema::create('driver_documents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // id_card | licence | insurance | photo
            $table->string('file_path');
            $table->string('status')->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note')->nullable();
            $table->timestamps();
        });

        /* Append-only KYC history: who decided what, when, and why. */
        Schema::create('driver_kyc_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
        });

        Schema::create('driver_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->string('platform'); // android | ios
            $table->string('push_token')->nullable();
            $table->string('device_name')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['driver_id', 'device_name']);
        });

        /*
         * Append-only location history.
         *
         * Kept rather than overwritten because an admin investigating a stuck
         * delivery needs to see where the driver actually went, and because
         * freshness is a property of a fix, not of a driver row.
         */
        Schema::create('driver_locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->decimal('lat', 9, 6);
            $table->decimal('lng', 9, 6);
            $table->char('h3_cell', 15);
            $table->unsignedSmallInteger('accuracy_m')->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['driver_id', 'recorded_at']);
            $table->index('h3_cell');
        });

        Schema::table('drivers', function (Blueprint $table): void {
            $table->foreign('current_location_id')->references('id')->on('driver_locations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('drivers', fn (Blueprint $t) => $t->dropForeign(['current_location_id']));
        Schema::dropIfExists('driver_locations');
        Schema::dropIfExists('driver_devices');
        Schema::dropIfExists('driver_kyc_events');
        Schema::dropIfExists('driver_documents');
        Schema::dropIfExists('driver_vehicles');
        Schema::dropIfExists('drivers');
    }
};
