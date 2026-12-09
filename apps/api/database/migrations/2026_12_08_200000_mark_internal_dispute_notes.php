<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Notes administrators keep to themselves (review L5).
 *
 * Every dispute event, administrators' comments included, was shown to the
 * restaurant. A comment can now be marked internal; the restaurant's view
 * leaves those out. Existing rows stay visible, as they were.
 *
 * Additive and safe on a live table: a constant default, no rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table dispute_events add column if not exists internal boolean not null default false');
    }

    public function down(): void
    {
        DB::statement('alter table dispute_events drop column if exists internal');
    }
};
