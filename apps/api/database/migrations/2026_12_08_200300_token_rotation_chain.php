<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Which token replaced which (review L9).
 *
 * A customer's app swaps its token for a new one every few days; the old one
 * keeps working for five minutes. Nothing noticed the old token being swapped
 * a second time, so a stolen token could be turned into an independent
 * 30-day sign-in while the real phone carried on. rotated_at and
 * replaced_by_id let the swap spot that and end the device's sign-ins.
 *
 * Additive: nullable columns, no rewrite. No foreign key: tokens are deleted
 * freely and the link is only read while both exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table personal_access_tokens add column if not exists rotated_at timestamp(0) with time zone null');
        DB::statement('alter table personal_access_tokens add column if not exists replaced_by_id bigint null');
    }

    public function down(): void
    {
        DB::statement('alter table personal_access_tokens drop column if exists replaced_by_id');
        DB::statement('alter table personal_access_tokens drop column if exists rotated_at');
    }
};
