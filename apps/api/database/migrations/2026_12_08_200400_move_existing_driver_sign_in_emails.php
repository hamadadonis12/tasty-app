<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Existing drivers' typed emails become contact details too (PR #53 review,
 * finding 6; review L6).
 *
 * Drivers who signed up before 2026_12_08_200100 still have the address they
 * typed - never verified - as their sign-in email, so an address already
 * claimed that way still blocks its real holder from being invited. For each
 * account that is only a driver:
 *   - the address is copied to drivers.contact_email (unless one is set);
 *   - users.email becomes driver-moved-<uuid>@drivers.tastylife.invalid.
 * Drivers sign in by phone, so nobody loses a way in.
 *
 * Skipped: accounts that are also an administrator, owner or staff member, or
 * belong to a restaurant (they sign in by email), addresses that are already
 * placeholders, and demo addresses under the reserved ".test" domain. No real
 * person can hold a ".test" address, so it blocks nobody, and it is what
 * demo:remove-accounts looks for: moving it would hide the demo drivers -
 * shared password, published phone numbers - from that command.
 *
 * Reversible: the "driver-moved-" form marks exactly the accounts changed
 * here. down() gives each its address back, unless someone else has taken
 * it since, in which case that account keeps its placeholder.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            with moved as (
                select u.id as user_id, u.email
                from users u
                join drivers d on d.user_id = u.id
                where u.email not like '%.invalid'
                  and u.email not like '%@customers.tastylife.local'
                  and lower(u.email) not like '%.test'
                  and not exists (
                      select 1 from model_has_roles mr
                      join roles r on r.id = mr.role_id
                      where mr.model_id = u.id and mr.model_type = 'App\Models\User'
                        and r.name in ('tastylife_admin', 'restaurant_owner', 'restaurant_staff')
                  )
                  and not exists (select 1 from restaurant_users ru where ru.user_id = u.id)
            ),
            contact as (
                update drivers d set contact_email = moved.email
                from moved where d.user_id = moved.user_id and d.contact_email is null
                returning d.user_id
            )
            update users u
            set email = 'driver-moved-' || gen_random_uuid() || '@drivers.tastylife.invalid'
            from moved where u.id = moved.user_id
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            update users u
            set email = d.contact_email
            from drivers d
            where d.user_id = u.id
              and u.email like 'driver-moved-%@drivers.tastylife.invalid'
              and d.contact_email is not null
              and not exists (select 1 from users other where lower(other.email) = lower(d.contact_email) and other.id <> u.id)
            SQL);
    }
};
