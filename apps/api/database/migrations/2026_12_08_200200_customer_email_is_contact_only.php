<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A customer's email is contact details, not an identity (review L8).
 *
 * Customers sign in by phone; their email is never verified and nothing looks
 * a customer up by it. Keeping it unique only did harm: "PATCH customer/me"
 * answered "already taken", so any signed-in customer could test whether an
 * address belonged to someone else, and whoever typed an address first kept
 * its real holder from adding it. The unique index becomes a plain one.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('create index concurrently if not exists customers_email_lower_index on customers (lower(email))');
        DB::statement('drop index concurrently if exists customers_email_lower_unique');
    }

    public function down(): void
    {
        // Refuses if two customers now share an address; merge them first.
        DB::statement('create unique index concurrently if not exists customers_email_lower_unique on customers (lower(email))');
        DB::statement('drop index concurrently if exists customers_email_lower_index');
    }
};
