<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained()->nullOnDelete();

            // The eleven backend-controlled stages.
            $table->string('stage')->default('offerPending')->index();

            $table->char('branch_h3', 15);
            $table->char('customer_h3', 15);

            // Kept for ETA and operational reporting. Pickup distance drives
            // ranking; the dropoff leg drives payout and zone validation.
            $table->unsignedSmallInteger('pickup_grid_distance')->nullable();
            $table->unsignedSmallInteger('dropoff_grid_distance')->nullable();

            $table->timestamp('pickup_eta_at')->nullable();
            $table->timestamp('dropoff_eta_at')->nullable();
            $table->integer('payout_centimes')->default(0);

            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();

            $table->timestamps();
        });

        /*
         * One *live* delivery per order.
         *
         * Not a plain unique on order_id: reassignment closes the existing
         * delivery and opens a new one rather than swapping the driver on the
         * old row, because rewriting it would erase which driver held the
         * order and for how long - exactly what an investigation into a stuck
         * delivery needs. So an order legitimately accumulates terminal
         * deliveries, and only the non-terminal one must be unique.
         */
        DB::statement(<<<'SQL'
            create unique index one_live_delivery_per_order
            on deliveries (order_id)
            where stage not in ('delivered', 'cancelled', 'reassigned')
        SQL);

        /*
         * One active delivery per driver, enforced by the database.
         *
         * A partial unique index rather than application logic, because the
         * check and the write would otherwise be two steps with a gap between
         * them - and that gap is exactly where a double assignment lands.
         */
        DB::statement(<<<'SQL'
            create unique index one_active_delivery_per_driver
            on deliveries (driver_id)
            where driver_id is not null
              and stage not in ('delivered', 'cancelled', 'reassigned')
        SQL);

        /* Append-only stage history. */
        Schema::create('delivery_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->string('from_stage')->nullable();
            $table->string('to_stage');
            $table->string('actor_type')->nullable(); // driver | admin | system
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['delivery_id', 'occurred_at']);
        });

        /* One row per dispatch run, so "why did nobody get this" is answerable. */
        Schema::create('dispatch_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('ring_reached');
            $table->unsignedSmallInteger('candidates_found');
            $table->string('outcome'); // offered | no_drivers_available | h3_unavailable
            $table->timestamp('occurred_at');
            $table->timestamps();
        });

        Schema::create('dispatch_attempt_rejections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dispatch_attempt_id')->constrained('dispatch_attempts', indexName: 'dar_attempt_fk')->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();

            // Which eligibility rule excluded this driver. Without it, an
            // admin looking at an unassigned order can only guess.
            $table->string('reason');
            $table->timestamps();
        });

        Schema::create('dispatch_offers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();

            // offered | accepted | declined | expired | superseded
            $table->string('status')->default('offered')->index();
            $table->unsignedSmallInteger('rank');
            $table->decimal('score', 10, 4)->nullable();

            /*
             * Set by the backend and sent to the app as an absolute instant.
             * The phone renders the remainder and can do nothing else - it
             * cannot extend, refresh or reinterpret the deadline.
             */
            $table->timestamp('expires_at');

            $table->timestamp('offered_at');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'status']);
        });

        /*
         * At most one accepted offer per delivery. This, not the service code,
         * is what makes two simultaneous acceptances produce one winner.
         */
        DB::statement(<<<'SQL'
            create unique index one_accepted_offer_per_delivery
            on dispatch_offers (delivery_id)
            where status = 'accepted'
        SQL);

        Schema::create('handover_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->unique()->constrained()->cascadeOnDelete();

            // Argon2id. The plaintext exists once, in the response to the
            // customer-side issue call, and is unrecoverable afterwards.
            $table->string('code_hash');
            $table->string('algo')->default('argon2id');

            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('handover_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained()->nullOnDelete();

            // success | invalid | locked | expired.
            //
            // The submitted value is deliberately not stored. Recording the
            // digits someone typed would recreate the exact leak the hashing
            // removes, and a near-miss is still most of the secret.
            $table->string('result');

            $table->string('ip_address', 45)->nullable();
            $table->timestamp('attempted_at');
            $table->timestamps();

            $table->index(['delivery_id', 'attempted_at']);
        });

        Schema::create('driver_earnings', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();

            /*
             * Unique. This is what makes "earnings created exactly once" true
             * under a retried completion, rather than trusting that no request
             * is ever delivered twice.
             */
            $table->foreignId('delivery_id')->unique()->constrained()->cascadeOnDelete();

            $table->integer('amount_centimes');
            $table->jsonb('breakdown')->nullable();
            $table->timestamp('earned_at');
            $table->timestamps();

            $table->index(['driver_id', 'earned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_earnings');
        Schema::dropIfExists('handover_attempts');
        Schema::dropIfExists('handover_codes');
        Schema::dropIfExists('dispatch_offers');
        Schema::dropIfExists('dispatch_attempt_rejections');
        Schema::dropIfExists('dispatch_attempts');
        Schema::dropIfExists('delivery_events');
        Schema::dropIfExists('deliveries');
    }
};
