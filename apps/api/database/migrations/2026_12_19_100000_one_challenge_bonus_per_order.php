<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The monthly order challenge gives its bonus as a 'bonus' ledger line tied
 * to the order that reached the milestone: at most one per order, so a
 * retried delivery completion cannot pay it twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create unique index if not exists one_challenge_bonus_per_order on loyalty_entries (order_id) where reason = 'bonus' and order_id is not null and note like 'challenge:%'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists one_challenge_bonus_per_order');
    }
};
