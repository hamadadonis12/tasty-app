<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Customer login accounts give back the real email they claimed (audit
 * NF-011). It stays on the customer record; the login account takes the
 * placeholder new sign-ins already get, so the person can be invited as owner
 * or staff with that address.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            update users u
               set email = c.public_id || '@customers.tastylife.local'
              from customers c
             where c.user_id = u.id
               and u.email not like '%@customers.tastylife.local'
               and not exists (
                   select 1 from model_has_roles mr
                     join roles r on r.id = mr.role_id
                    where mr.model_id = u.id and mr.model_type = 'App\Models\User' and r.name <> 'customer'
               )
            SQL);
    }

    public function down(): void
    {
        // Nothing to undo safely: the real address is still on the customer.
    }
};
