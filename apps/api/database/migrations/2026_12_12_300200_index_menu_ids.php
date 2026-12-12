<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes on the new menu_id columns (restaurant ops, item 4), built
 * concurrently so the menu tables stay writable meanwhile. A re-run after a
 * failed build first drops the INVALID index it left behind.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'menu_categories_menu_id_index' => 'create index concurrently if not exists menu_categories_menu_id_index on menu_categories (menu_id)',
        'menu_availability_windows_menu_id_index' => 'create index concurrently if not exists menu_availability_windows_menu_id_index on menu_availability_windows (menu_id)',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $create) {
            $invalid = DB::selectOne(<<<'SQL'
                select 1 as present
                from pg_index i
                join pg_class c on c.oid = i.indexrelid
                join pg_namespace n on n.oid = c.relnamespace
                where c.relname = ? and n.nspname = current_schema() and not i.indisvalid
                SQL, [$name]);

            if ($invalid !== null) {
                DB::statement("drop index concurrently if exists {$name}");
            }

            DB::statement($create);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index concurrently if exists {$name}");
        }
    }
};
