<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Order and delivery history name who acted with a real link (audit NF-056).
 *
 * actor_id held a customer id, a driver id or a user id depending on
 * actor_type, so the database could not check it, nothing could join it
 * without knowing the type, and a future orders or delivery service could not
 * resolve it without reaching into three other modules' tables. Every one of
 * those actors is a login, so actor_user_id now always names the users row,
 * with a foreign key. actor_type stays (who, by role). actor_id is still
 * written for one release, so nothing reading it breaks mid-deploy; nothing
 * in the API reads it any more, and a later migration drops it.
 *
 * Rows written before this are filled in here: customers and drivers through
 * their user_id, users and admins as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['order_events', 'delivery_events'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->foreignId('actor_user_id')->nullable()->after('actor_id')
                    ->constrained('users')->nullOnDelete();
                $t->index('actor_user_id');
            });
        }

        $this->backfill();
    }

    /** Public so a test can check it on rows written the old way. */
    public function backfill(): void
    {
        foreach (['order_events', 'delivery_events'] as $table) {
            DB::statement("update {$table} e set actor_user_id = c.user_id
                from customers c
                where e.actor_type = 'customer' and e.actor_id = c.id and e.actor_user_id is null");
            DB::statement("update {$table} e set actor_user_id = d.user_id
                from drivers d
                where e.actor_type = 'driver' and e.actor_id = d.id and e.actor_user_id is null");
            DB::statement("update {$table} e set actor_user_id = u.id
                from users u
                where e.actor_type in ('user', 'admin') and e.actor_id = u.id and e.actor_user_id is null");
        }
    }

    public function down(): void
    {
        foreach (['order_events', 'delivery_events'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropConstrainedForeignId('actor_user_id');
            });
        }
    }
};
