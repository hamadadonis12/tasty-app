<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * Links the database itself now keeps (audit NF-057).
 *
 *   customers.default_address_id    -> customer_addresses, emptied when the
 *                                      address is deleted
 *   otp_codes.pending_registration_id -> pending_registrations, emptied when
 *                                      the registration is removed
 *   customers.user_id               one customer profile per login
 *
 * Without them the database allowed a default address that no longer exists
 * (or belongs to someone else) and two customer profiles for one login.
 *
 * Rows that break a rule are put right first, and each repair is logged:
 *   - a default address that is missing or not the customer's own is emptied
 *     (the app then falls back to the customer's other addresses);
 *   - a signup code pointing at a missing registration loses the link (the
 *     code was already useless; it is pruned within a day);
 *   - when two profiles share one login, the oldest keeps it and the others
 *     are detached. Signing in is by phone, and a profile with no login is
 *     given a fresh one the next time its owner signs in, so nobody loses
 *     their orders or their way in.
 */
return new class extends Migration
{
    public function up(): void
    {
        $emptied = DB::update('
            update customers c set default_address_id = null
             where c.default_address_id is not null
               and not exists (select 1 from customer_addresses a
                                where a.id = c.default_address_id and a.customer_id = c.id)
        ');

        $unlinked = DB::update('
            update otp_codes o set pending_registration_id = null
             where o.pending_registration_id is not null
               and not exists (select 1 from pending_registrations p where p.id = o.pending_registration_id)
        ');

        $detached = DB::update('
            update customers c set user_id = null
             where c.user_id is not null
               and exists (select 1 from customers older
                            where older.user_id = c.user_id and older.id < c.id)
        ');

        if ($emptied + $unlinked + $detached > 0) {
            Log::warning('Database links: rows repaired before adding the rules (audit NF-057).', [
                'default_addresses_emptied' => $emptied,
                'signup_codes_unlinked' => $unlinked,
                'duplicate_profiles_detached_from_login' => $detached,
            ]);
        }

        DB::statement('create index if not exists customers_default_address_id_fk_index on customers (default_address_id)');
        DB::statement('create index if not exists otp_codes_pending_registration_id_fk_index on otp_codes (pending_registration_id)');

        DB::statement('
            alter table customers add constraint customers_default_address_id_foreign
                foreign key (default_address_id) references customer_addresses (id) on delete set null
        ');
        DB::statement('
            alter table otp_codes add constraint otp_codes_pending_registration_id_foreign
                foreign key (pending_registration_id) references pending_registrations (id) on delete set null
        ');

        // Unique, and still allows any number of profiles with no login.
        DB::statement('create unique index customers_user_id_unique on customers (user_id)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists customers_user_id_unique');
        DB::statement('alter table otp_codes drop constraint if exists otp_codes_pending_registration_id_foreign');
        DB::statement('alter table customers drop constraint if exists customers_default_address_id_foreign');
        DB::statement('drop index if exists otp_codes_pending_registration_id_fk_index');
        DB::statement('drop index if exists customers_default_address_id_fk_index');
    }
};
