<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Why support gave goodwill points (plan S5): a code from
 * App\Domain\Customers\GoodwillReason, so the customer's Rewards can say
 * "Late order credit" rather than only "A gift from TastyLife". Support's
 * own words stay in `note`, for staff.
 *
 * Only on goodwill lines. Lines written before this have none and keep
 * their old wording. A nullable column without a default: PostgreSQL adds
 * it without rewriting the table, and the check holds for every existing
 * row (all null), so it is added valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_entries', function (Blueprint $table): void {
            $table->string('goodwill_reason', 24)->nullable();
        });

        DB::statement("alter table loyalty_entries add constraint loyalty_entries_goodwill_reason_known check (goodwill_reason is null or (reason = 'goodwill' and goodwill_reason in ('late_order', 'missing_item', 'wrong_item', 'quality', 'other')))");
    }

    public function down(): void
    {
        DB::statement('alter table loyalty_entries drop constraint if exists loyalty_entries_goodwill_reason_known');

        Schema::table('loyalty_entries', function (Blueprint $table): void {
            $table->dropColumn('goodwill_reason');
        });
    }
};
