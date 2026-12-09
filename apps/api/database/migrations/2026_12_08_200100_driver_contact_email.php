<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The email a driver gave when applying, kept as contact details only
 * (review L6).
 *
 * It used to become the driver's sign-in address (users.email), which is
 * unique and was never verified, so anyone could apply as a driver with
 * someone else's address and block that person from being invited as an
 * owner or administrator. The sign-in account now gets a placeholder, as
 * customers' do (audit NF-011), and the address given is kept here, not
 * unique and marked as unverified wherever it is shown.
 *
 * Additive: a nullable column, no rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table drivers add column if not exists contact_email varchar(190) null');
    }

    public function down(): void
    {
        DB::statement('alter table drivers drop column if exists contact_email');
    }
};
