<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Several menus per restaurant, given to branches (restaurant ops, item 4).
 *
 * - menus: a restaurant's menus ("Main menu", "Breakfast").
 * - branch_menus: which menus each branch sells. A menu given to several
 *   branches is shared: one edit changes it everywhere.
 * - menu_categories.menu_id: the menu a section belongs to.
 * - menu_availability_windows.menu_id: serving times for a whole menu (a
 *   breakfast menu), beside the existing ones for a section or a dish.
 * - branch_menu_items.price_centimes: a branch's own price for a dish; null
 *   sells it at the menu price.
 *
 * Every restaurant's existing sections become its "Main menu", given to all
 * its branches, so customers see exactly what they saw before.
 *
 * Foreign keys and checks on existing tables are added NOT VALID and then
 * validated; the indexes on the new columns are built concurrently in the
 * next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menus', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['restaurant_id', 'position']);
        });

        Schema::create('branch_menus', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();

            $table->unique(['branch_id', 'menu_id']);
            $table->index('menu_id');
        });

        Schema::table('menu_categories', function (Blueprint $table): void {
            $table->unsignedBigInteger('menu_id')->nullable();
        });
        DB::statement('alter table menu_categories add constraint menu_categories_menu_id_foreign foreign key (menu_id) references menus (id) on delete cascade not valid');
        DB::statement('alter table menu_categories validate constraint menu_categories_menu_id_foreign');

        Schema::table('menu_availability_windows', function (Blueprint $table): void {
            $table->unsignedBigInteger('menu_id')->nullable();
        });
        DB::statement('alter table menu_availability_windows add constraint menu_availability_windows_menu_id_foreign foreign key (menu_id) references menus (id) on delete cascade not valid');
        DB::statement('alter table menu_availability_windows validate constraint menu_availability_windows_menu_id_foreign');
        DB::statement('alter table menu_availability_windows add constraint menu_windows_one_owner_v2 check (num_nonnulls(menu_category_id, menu_item_id, menu_id) = 1) not valid');
        DB::statement('alter table menu_availability_windows validate constraint menu_windows_one_owner_v2');
        DB::statement('alter table menu_availability_windows drop constraint if exists menu_windows_one_owner');

        Schema::table('branch_menu_items', function (Blueprint $table): void {
            $table->bigInteger('price_centimes')->nullable();
        });
        DB::statement('alter table branch_menu_items add constraint branch_menu_items_price check (price_centimes is null or price_centimes >= 0) not valid');
        DB::statement('alter table branch_menu_items validate constraint branch_menu_items_price');

        $this->backfill();
    }

    /**
     * Every restaurant's menu so far becomes its "Main menu", for all its
     * branches. Safe to run again: it only fills what is missing.
     */
    public function backfill(): void
    {
        DB::statement(<<<'SQL'
            insert into menus (public_id, restaurant_id, name, position, created_at, updated_at)
            select gen_random_uuid(), r.id, 'Main menu', 0, now(), now()
            from restaurants r
            where not exists (select 1 from menus m where m.restaurant_id = r.id)
            SQL);
        DB::statement(<<<'SQL'
            update menu_categories c set menu_id = m.id
            from menus m
            where m.restaurant_id = c.restaurant_id and c.menu_id is null
            SQL);
        DB::statement(<<<'SQL'
            insert into branch_menus (branch_id, menu_id, position, created_at, updated_at)
            select b.id, m.id, 0, now(), now()
            from branches b join menus m on m.restaurant_id = b.restaurant_id
            on conflict (branch_id, menu_id) do nothing
            SQL);
    }

    public function down(): void
    {
        // Only a restaurant still on its single migrated menu, with no
        // branch prices, can go back without losing what owners set up.
        $more = DB::table('menus')->select('restaurant_id')->groupBy('restaurant_id')->havingRaw('count(*) > 1')->exists()
            || DB::table('branch_menu_items')->whereNotNull('price_centimes')->exists()
            || DB::table('menu_availability_windows')->whereNotNull('menu_id')->exists();

        if ($more) {
            throw new RuntimeException('Rolling back would lose menus, branch prices or menu serving times that owners set up. This migration refuses.');
        }

        DB::statement('alter table branch_menu_items drop constraint if exists branch_menu_items_price');
        Schema::table('branch_menu_items', fn (Blueprint $t) => $t->dropColumn('price_centimes'));
        DB::statement('alter table menu_availability_windows add constraint menu_windows_one_owner check ((menu_category_id is null) <> (menu_item_id is null))');
        DB::statement('alter table menu_availability_windows drop constraint if exists menu_windows_one_owner_v2');
        Schema::table('menu_availability_windows', fn (Blueprint $t) => $t->dropConstrainedForeignId('menu_id'));
        Schema::table('menu_categories', fn (Blueprint $t) => $t->dropConstrainedForeignId('menu_id'));
        Schema::dropIfExists('branch_menus');
        Schema::dropIfExists('menus');
    }
};
