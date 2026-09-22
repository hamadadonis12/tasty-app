<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();

            // Null means the whole restaurant. A promotion can also be pinned
            // to one branch, which is how a new location gets a launch push
            // without advertising the others.
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();

            /*
             * Always 'manual' in v1.
             *
             * The column exists now so paid placements can be added later
             * without a migration against live rows, and so the ordering
             * service has somewhere to branch. Billing, bidding, paid ranking
             * and merchant self-service are explicitly not built, and no
             * column for any of them is created here.
             */
            $table->string('type')->default('manual')->index();

            $table->string('placement'); // explore_featured | explore_banner | explore_collection

            // Higher sorts first. Ties break deterministically on the
            // promotion id, so equal-priority rows do not shuffle between
            // requests.
            $table->unsignedSmallInteger('priority')->default(0);

            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();

            // scheduled | active | paused | stopped | expired
            $table->string('state')->default('scheduled')->index();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['placement', 'state', 'priority']);
        });

        /* Append-only state history, so every change names who made it. */
        Schema::create('promotion_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_id')->constrained()->cascadeOnDelete();
            $table->string('from_state')->nullable();
            $table->string('to_state');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_events');
        Schema::dropIfExists('promotions');
    }
};
