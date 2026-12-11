<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes on the phone fingerprints (tracker G-71), built concurrently so
 * the tables stay writable meanwhile.
 *
 * One account per number is now enforced on the fingerprint: the number
 * itself is ciphertext that differs every time it is written. The old
 * indexes on `phone` stay for now: they serve the lookup of a row not yet
 * encrypted (HasEncryptedPhone::wherePhone). Once
 * `privacy:encrypt-contacts --check` reports nothing left, a later release
 * may drop them together with that fallback.
 *
 * A re-run after a failed concurrent build first drops the INVALID index it
 * left behind (as 2026_12_08_110000 does).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'users_phone_hash_unique' => 'create unique index concurrently if not exists users_phone_hash_unique on users (phone_hash)',
        'customers_phone_hash_unique' => 'create unique index concurrently if not exists customers_phone_hash_unique on customers (phone_hash)',
        'otp_codes_phone_hash_purpose_consumed_at_index' => 'create index concurrently if not exists otp_codes_phone_hash_purpose_consumed_at_index on otp_codes (phone_hash, purpose, consumed_at)',
        'pending_registrations_phone_hash_index' => 'create index concurrently if not exists pending_registrations_phone_hash_index on pending_registrations (phone_hash)',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $create) {
            $invalid = DB::selectOne(<<<'SQL'
                select 1 as present
                from pg_index i
                join pg_class c on c.oid = i.indexrelid
                join pg_namespace n on n.oid = c.relnamespace
                where c.relname = ? and n.nspname = current_schema() and not i.indisvalid
                SQL, [$name]);

            if ($invalid !== null) {
                DB::statement("drop index concurrently if exists {$name}");
            }

            DB::statement($create);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index concurrently if exists {$name}");
        }
    }
};
