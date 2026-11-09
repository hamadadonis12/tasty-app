<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Which currency an amount is in.
 *
 * Kinshasa prices in both Congolese francs and US dollars, and every amount
 * here was a bare integer of "centimes" with the franc assumed. A restaurant
 * that priced in dollars would have had its 12.00 read as 12 francs.
 *
 * A restaurant prices in one currency. An order and a driver's earning copy
 * theirs when the money is fixed, so a restaurant that later changes currency
 * cannot relabel what was already paid. Everything existing is CDF, which is
 * what it always meant.
 */
return new class extends Migration
{
    private array $tables = ['restaurants', 'orders', 'driver_earnings'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->char('currency', 3)->default('CDF'));
            DB::statement("alter table \"{$table}\" add constraint \"{$table}_currency_known\" check (currency in ('CDF', 'USD'))");
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            DB::statement("alter table \"{$table}\" drop constraint if exists \"{$table}_currency_known\"");
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('currency'));
        }
    }
};
