<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The statement line kinds once both 8 December changes are in: cash a
 * restaurant or driver already holds (review F1, F4) and drivers' tips
 * (tracker #54). Each of those migrations rewrote the list with only its own
 * new kind, and the tips one runs second, so cash lines were refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table settlement_lines drop constraint if exists settlement_lines_kind_known');
        DB::statement("alter table settlement_lines add constraint settlement_lines_kind_known check (kind in ('order', 'delivery', 'tip', 'adjustment', 'cash')) not valid");
        DB::statement('alter table settlement_lines validate constraint settlement_lines_kind_known');
    }

    public function down(): void
    {
        // Back to the list the tips migration left.
        DB::statement('alter table settlement_lines drop constraint if exists settlement_lines_kind_known');
        DB::statement("alter table settlement_lines add constraint settlement_lines_kind_known check (kind in ('order', 'delivery', 'tip', 'adjustment')) not valid");
        DB::statement('alter table settlement_lines validate constraint settlement_lines_kind_known');
    }
};
