<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Hidden, not erased.
 *
 * A restaurant, branch or menu item that is removed still appears on every
 * receipt, earning and report that mentions it. Deleting the row either fails
 * on those references or, where a reference cascades, takes history with it.
 * Soft-deleted rows disappear from browsing and from every lookup that starts
 * from them, while the relations that point at them from history keep
 * resolving.
 */
return new class extends Migration
{
    private array $tables = ['restaurants', 'branches', 'menu_categories', 'menu_items'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->softDeletesTz());
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropSoftDeletesTz());
        }
    }
};
