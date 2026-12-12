<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Restaurant portal: answering reviews, reporting abusive ones, and dish
 * photos in several sizes.
 *
 * order_ratings gains the restaurant's public reply (checked before it is
 * saved: no phone numbers, no email addresses, a length limit) and a report
 * to administrators. Who replied or reported is a plain user number: users
 * belong to another module (CrossModuleForeignKeysTest).
 *
 * menu_items.image_variants holds the smaller copies made from the cover
 * photo: {"thumb": path, "medium": path}. Null for photos uploaded before.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table order_ratings add column if not exists reply text null');
        DB::statement('alter table order_ratings add column if not exists replied_at timestamp(0) with time zone null');
        DB::statement('alter table order_ratings add column if not exists replied_by bigint null');
        DB::statement('alter table order_ratings add column if not exists reported_at timestamp(0) with time zone null');
        DB::statement('alter table order_ratings add column if not exists reported_by bigint null');
        DB::statement('alter table order_ratings add column if not exists report_reason varchar(40) null');
        DB::statement('alter table order_ratings add column if not exists report_note varchar(500) null');
        DB::statement('alter table order_ratings drop constraint if exists order_ratings_reply_length');
        DB::statement('alter table order_ratings add constraint order_ratings_reply_length check (reply is null or char_length(reply) <= 600) not valid');
        DB::statement('alter table order_ratings validate constraint order_ratings_reply_length');

        $invalid = DB::selectOne(<<<'SQL'
            select 1 as present from pg_index i join pg_class c on c.oid = i.indexrelid
            join pg_namespace n on n.oid = c.relnamespace
            where c.relname = 'order_ratings_reported_index' and n.nspname = current_schema() and not i.indisvalid
            SQL);
        if ($invalid !== null) {
            DB::statement('drop index concurrently if exists order_ratings_reported_index');
        }
        DB::statement('create index concurrently if not exists order_ratings_reported_index on order_ratings (reported_at) where reported_at is not null');

        DB::statement('alter table menu_items add column if not exists image_variants jsonb null');
    }

    public function down(): void
    {
        DB::statement('alter table menu_items drop column if exists image_variants');
        DB::statement('drop index concurrently if exists order_ratings_reported_index');
        DB::statement('alter table order_ratings drop constraint if exists order_ratings_reply_length');
        foreach (['report_note', 'report_reason', 'reported_by', 'reported_at', 'replied_by', 'replied_at', 'reply'] as $column) {
            DB::statement("alter table order_ratings drop column if exists {$column}");
        }
    }
};
