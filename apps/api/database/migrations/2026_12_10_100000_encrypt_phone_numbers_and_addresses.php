<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phone numbers and delivery addresses encrypted at rest (tracker G-71).
 *
 * Expand only, safe on a live database:
 * - a `phone_hash` column (the keyed fingerprint used for lookups) beside
 *   each phone number; nullable, so adding it touches no row;
 * - the encrypted columns widened to text (ciphertext is several times
 *   longer than the value). varchar to text needs no rewrite of the table
 *   in PostgreSQL, so it takes only a moment's lock.
 *
 * Existing rows are then encrypted by `privacy:encrypt-contacts`, in batches
 * of 500 by id, each batch its own transaction: stopped half way, a re-run
 * carries on where it stopped. It runs here once so a normal deploy ends
 * with everything encrypted, and hourly afterwards (routes/console.php) to
 * sweep up anything a container of the previous release wrote in plain text
 * while the deploy was going on. Until a row is done, the application reads
 * its plain value and finds it by number (HasEncryptedPhone::wherePhone).
 *
 * The fingerprint indexes are built concurrently in the next migration.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const WIDEN = [
        'users' => ['phone'],
        'customers' => ['phone'],
        'otp_codes' => ['phone'],
        'pending_registrations' => ['phone'],
        'customer_addresses' => ['address', 'building', 'unit', 'floor', 'landmark', 'instructions'],
    ];

    public function up(): void
    {
        foreach (['users', 'customers', 'otp_codes', 'pending_registrations'] as $table) {
            if (! Schema::hasColumn($table, 'phone_hash')) {
                DB::statement("alter table {$table} add column phone_hash char(64) null");
            }
        }

        foreach (self::WIDEN as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("alter table {$table} alter column {$column} type text");
            }
        }

        Artisan::call('privacy:encrypt-contacts');
    }

    /**
     * Back to plain values, then the fingerprints go. The columns stay text:
     * narrowing them again could fail on a long address and gains nothing.
     */
    public function down(): void
    {
        Artisan::call('privacy:encrypt-contacts', ['--decrypt' => true]);

        foreach (['users', 'customers', 'otp_codes', 'pending_registrations'] as $table) {
            DB::statement("alter table {$table} drop column if exists phone_hash");
        }
    }
};
