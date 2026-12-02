<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The daily clean-up reads these columns (audit NF-058).
 *
 * model:prune removes realtime events, one-time codes, idempotency keys and
 * abandoned signups by age, and now old handover attempts too. None of those
 * columns had an index, so every run read the whole table - the fastest
 * growing one in the schema among them.
 */
return new class extends Migration
{
    private const INDEXES = [
        'realtime_events_created_at_index' => ['realtime_events', 'created_at'],
        'otp_codes_created_at_index' => ['otp_codes', 'created_at'],
        'idempotency_keys_created_at_index' => ['idempotency_keys', 'created_at'],
        'pending_registrations_created_at_index' => ['pending_registrations', 'created_at'],
        'handover_attempts_attempted_at_index' => ['handover_attempts', 'attempted_at'],
        'driver_location_history_default_created_at_index' => ['driver_location_history_default', 'created_at'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => [$table, $column]) {
            DB::statement(sprintf('create index if not exists "%s" on "%s" ("%s")', $name, $table, $column));
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement(sprintf('drop index if exists "%s"', $name));
        }
    }
};
