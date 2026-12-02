<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        /*
         * Zone membership is held as a set of H3 cells rather than a polygon.
         * At resolution 8 the whole built-up area of Kinshasa is roughly 2,700
         * cells, so "is this point in the zone" is an indexed lookup on a
         * char(15) rather than a geometry operation, and it uses the same cell
         * identity dispatch already works in.
         */
        Schema::create('delivery_zone_cells', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_zone_id')->constrained()->cascadeOnDelete();
            $table->char('h3_cell', 15);
            $table->timestamps();

            $table->unique(['delivery_zone_id', 'h3_cell']);
            $table->index('h3_cell');
        });

        Schema::create('restaurants', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('cover_path')->nullable();

            // pending -> active -> suspended | closed. A suspended restaurant
            // cannot be promoted and must not appear as orderable.
            $table->string('status')->default('pending')->index();
            $table->string('status_reason')->nullable();

            $table->timestamps();
        });

        Schema::create('restaurant_users', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // owner | staff. The owner role is restaurant-wide; staff may be
            // narrowed to specific branches through restaurant_user_branches.
            $table->string('role');

            $table->timestamps();
            $table->unique(['restaurant_id', 'user_id']);
        });

        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_zone_id')->nullable()->constrained()->nullOnDelete();

            $table->string('name');
            $table->string('address');
            $table->decimal('lat', 9, 6);
            $table->decimal('lng', 9, 6);

            // Derived from lat/lng by the backend on write. Never accepted from
            // a client - a branch that could declare its own cell could place
            // itself next to every driver in the city.
            $table->char('h3_cell', 15)->index();

            $table->string('timezone')->default('Africa/Kinshasa');
            $table->string('status')->default('active')->index();
            $table->unsignedSmallInteger('preparation_minutes')->default(20);
            $table->string('contact_phone')->nullable();

            $table->timestamps();
        });

        /*
         * Scopes a staff member to particular branches. An empty set means the
         * whole restaurant, which is what an owner gets.
         */
        Schema::create('restaurant_user_branches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['restaurant_user_id', 'branch_id']);
        });

        Schema::create('branch_hours', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();

            // 0 = Monday, matching Carbon's ISO weekday minus one.
            $table->unsignedTinyInteger('weekday');

            $table->time('opens_at');
            $table->time('closes_at');
            $table->timestamps();

            // Several rows per weekday are allowed on purpose: a kitchen that
            // serves lunch and dinner but closes between them has two.
            $table->index(['branch_id', 'weekday']);
        });

        Schema::create('branch_closures', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->string('reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_closures');
        Schema::dropIfExists('branch_hours');
        Schema::dropIfExists('restaurant_user_branches');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('restaurant_users');
        Schema::dropIfExists('restaurants');
        Schema::dropIfExists('delivery_zone_cells');
        Schema::dropIfExists('delivery_zones');
    }
};
