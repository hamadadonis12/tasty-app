<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Identity document files are deleted a set time after the review decision
 * (tracker G-71, `drivers:prune-documents`). The row stays - it is the
 * record that a document was sent and how it was decided - with its file
 * path emptied and the time of removal noted.
 *
 * A nullable column and dropping NOT NULL change no row: safe on a live
 * database.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table driver_documents add column if not exists file_removed_at timestamp(0) with time zone null');
        DB::statement('alter table driver_documents alter column file_path drop not null');
    }

    /**
     * A removed file's row has no path to give back: it gets an empty one, so
     * NOT NULL can come back without inventing a file.
     */
    public function down(): void
    {
        DB::table('driver_documents')->whereNull('file_path')->update(['file_path' => '']);
        DB::statement('alter table driver_documents alter column file_path set not null');
        DB::statement('alter table driver_documents drop column if exists file_removed_at');
    }
};
