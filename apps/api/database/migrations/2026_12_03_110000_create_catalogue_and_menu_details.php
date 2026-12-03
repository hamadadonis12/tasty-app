<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The catalogue as real data (audit G-111) and the menu details customers ask
 * about (audit G-125).
 *
 * Cuisines, tags and ratings were bundled demo values in the customer app.
 * Cuisines and tags are now lists administrators keep (in English and
 * French) and owners choose from; ratings come from customers after a
 * delivered order, one per order, and can be hidden by a moderator.
 *
 * Menus gain serving times (breakfast, lunch), allergens and dietary marks
 * (stored as codes and translated when shown), several photos per dish, and
 * combos sold at one bundle price.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['cuisines', 'tags'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->uuid('public_id')->unique();
                $table->string('code', 60)->unique();
                $table->string('name_en', 80);
                $table->string('name_fr', 80);
                $table->boolean('active')->default(true);
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestampsTz();
            });
        }

        $now = now();
        foreach ([
            ['congolese', 'Congolese', 'Congolaise'], ['grill', 'Grill', 'Grillades'], ['burgers', 'Burgers', 'Burgers'],
            ['pizza', 'Pizza', 'Pizza'], ['chicken', 'Chicken', 'Poulet'], ['seafood', 'Seafood', 'Fruits de mer'],
            ['lebanese', 'Lebanese', 'Libanaise'], ['indian', 'Indian', 'Indienne'], ['chinese', 'Chinese', 'Chinoise'],
            ['breakfast', 'Breakfast', 'Petit-déjeuner'], ['desserts', 'Desserts', 'Desserts'], ['drinks', 'Drinks', 'Boissons'],
        ] as $i => [$code, $en, $fr]) {
            DB::table('cuisines')->insert(['public_id' => (string) Str::uuid(), 'code' => $code, 'name_en' => $en,
                'name_fr' => $fr, 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach ([
            ['family-friendly', 'Family friendly', 'Familial'], ['late-night', 'Late night', 'Tard le soir'],
            ['quick-bite', 'Quick bite', 'Sur le pouce'], ['healthy', 'Healthy', 'Sain'],
            ['local-favourite', 'Local favourite', 'Incontournable local'], ['halal', 'Halal', 'Halal'],
        ] as $i => [$code, $en, $fr]) {
            DB::table('tags')->insert(['public_id' => (string) Str::uuid(), 'code' => $code, 'name_en' => $en,
                'name_fr' => $fr, 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
        }

        Schema::create('restaurant_cuisines', function (Blueprint $table): void {
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cuisine_id')->constrained()->restrictOnDelete();
            $table->primary(['restaurant_id', 'cuisine_id']);
            $table->index('cuisine_id');
        });

        Schema::create('restaurant_tags', function (Blueprint $table): void {
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->restrictOnDelete();
            $table->primary(['restaurant_id', 'tag_id']);
            $table->index('tag_id');
        });

        /*
         * One rating per delivered order: the restaurant always, the driver
         * when there was one. The comment is the customer's own words and is
         * stored as written.
         */
        Schema::create('order_ratings', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('restaurant_score');
            $table->unsignedSmallInteger('driver_score')->nullable();
            $table->text('comment')->nullable();
            // published | hidden. A hidden rating counts for nothing.
            $table->string('status', 16)->default('published');
            $table->string('moderation_code', 40)->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('moderated_at')->nullable();
            $table->timestampsTz();

            $table->index(['restaurant_id', 'status']);
            $table->index(['driver_id', 'status']);
            $table->index('customer_id');
            $table->index('branch_id');
            $table->index('moderated_by');
        });
        DB::statement('alter table order_ratings add constraint order_ratings_scores check (restaurant_score between 1 and 5 and (driver_score is null or driver_score between 1 and 5))');
        DB::statement("alter table order_ratings add constraint order_ratings_status_known check (status in ('published', 'hidden'))");

        // Averages kept beside the record they describe, recomputed from the
        // ratings whenever one is added or moderated.
        foreach (['restaurants', 'drivers'] as $t) {
            Schema::table($t, function (Blueprint $table): void {
                $table->unsignedInteger('rating_count')->default(0);
                $table->unsignedBigInteger('rating_total')->default(0);
            });
        }

        // --- Menus -----------------------------------------------------------

        Schema::table('menu_items', function (Blueprint $table): void {
            // Codes (App\Domain\Menus\Allergen, DietaryMark), never sentences.
            $table->jsonb('allergens')->default('[]');
            $table->jsonb('dietary')->default('[]');
        });

        /*
         * When a category or a dish is served, in the branch's local time.
         * A dish with windows of its own follows those; otherwise its
         * category's; with neither, it is served whenever the branch is open.
         */
        Schema::create('menu_availability_windows', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('menu_category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained()->cascadeOnDelete();
            // 0 = Monday, as branch_hours.
            $table->unsignedSmallInteger('weekday');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->timestampsTz();

            $table->index('menu_category_id');
            $table->index('menu_item_id');
        });
        DB::statement('alter table menu_availability_windows add constraint menu_windows_one_owner check ((menu_category_id is null) <> (menu_item_id is null))');
        DB::statement('alter table menu_availability_windows add constraint menu_windows_weekday check (weekday between 0 and 6)');
        DB::statement('alter table menu_availability_windows add constraint menu_windows_order check (starts_at < ends_at)');

        // Photos beyond the cover (menu_items.image_path stays the cover).
        Schema::create('menu_item_photos', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();

            $table->index(['menu_item_id', 'position']);
        });

        Schema::create('menu_combos', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->bigInteger('price_centimes');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index('restaurant_id');
        });
        DB::statement('alter table menu_combos add constraint menu_combos_price check (price_centimes >= 0)');

        Schema::create('menu_combo_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('menu_combo_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->timestampsTz();

            $table->unique(['menu_combo_id', 'menu_item_id']);
            $table->index('menu_item_id');
        });
        DB::statement('alter table menu_combo_items add constraint menu_combo_items_quantity check (quantity between 1 and 20)');

        /*
         * An ordered combo is one line at the bundle price, with what was in
         * it copied beside it - so the kitchen sees the dishes and a later
         * change to the combo cannot rewrite the order.
         */
        Schema::table('order_items', function (Blueprint $table): void {
            $table->foreignId('menu_combo_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('components')->nullable();
            $table->index('menu_combo_id');
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('order_ratings');

        Schema::table('order_items', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('menu_combo_id');
            $t->dropColumn('components');
        });
        Schema::dropIfExists('menu_combo_items');
        Schema::dropIfExists('menu_combos');
        Schema::dropIfExists('menu_item_photos');
        Schema::dropIfExists('menu_availability_windows');
        Schema::table('menu_items', fn (Blueprint $t) => $t->dropColumn(['allergens', 'dietary']));
        foreach (['restaurants', 'drivers'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn(['rating_count', 'rating_total']));
        }
        Schema::dropIfExists('order_ratings');
        Schema::dropIfExists('restaurant_tags');
        Schema::dropIfExists('restaurant_cuisines');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('cuisines');
    }
};
