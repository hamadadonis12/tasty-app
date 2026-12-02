<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The database refuses values the code never writes (audit G-36), and the
 * reports' busiest filters get indexes (audit G-42).
 *
 * The rules are added NOT VALID: they hold for every new or changed row at
 * once, but an old bad row cannot stop a release.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var array<string, string> name => table and rule */
    private array $rules = [
        'branches_lat_lng_in_range' => 'branches|lat between -90 and 90 and lng between -180 and 180',
        'customer_addresses_lat_lng_in_range' => 'customer_addresses|lat between -90 and 90 and lng between -180 and 180',
        'driver_locations_lat_lng_in_range' => 'driver_locations|lat between -90 and 90 and lng between -180 and 180',
        'payments_currency_known' => "payments|currency in ('CDF', 'USD')",
        'driver_documents_type_known' => "driver_documents|type in ('id_card', 'licence', 'insurance', 'photo')",
        'driver_documents_status_known' => "driver_documents|status in ('pending', 'approved', 'rejected', 'superseded')",
        'loyalty_entries_reason_known' => "loyalty_entries|reason in ('earned', 'redeemed', 'reversed', 'adjustment', 'bonus')",
        'promotions_end_after_start' => 'promotions|ends_at is null or ends_at > starts_at',
    ];

    /** @var array<string, string> */
    private array $indexes = [
        'orders_branch_cancelled_at_index' => 'orders (branch_id, cancelled_at)',
        'orders_branch_placed_at_index' => 'orders (branch_id, placed_at)',
        'orders_placed_at_index' => 'orders (placed_at)',
        'orders_delivered_at_index' => 'orders (delivered_at)',
        'orders_cancelled_at_index' => 'orders (cancelled_at)',
        'driver_earnings_earned_at_index' => 'driver_earnings (earned_at)',
        'dispatch_offers_offered_at_index' => 'dispatch_offers (offered_at)',
        'dispatch_attempts_occurred_at_index' => 'dispatch_attempts (occurred_at)',
    ];

    public function up(): void
    {
        foreach ($this->rules as $name => $spec) {
            [$table, $rule] = explode('|', $spec, 2);
            DB::statement("alter table {$table} drop constraint if exists {$name}");
            DB::statement("alter table {$table} add constraint {$name} check ({$rule}) not valid");
        }

        foreach ($this->indexes as $name => $on) {
            DB::statement("create index if not exists {$name} on {$on}");
        }
    }

    public function down(): void
    {
        foreach ($this->rules as $name => $spec) {
            $table = explode('|', $spec, 2)[0];
            DB::statement("alter table {$table} drop constraint if exists {$name}");
        }

        foreach (array_keys($this->indexes) as $name) {
            DB::statement("drop index if exists {$name}");
        }
    }
};
