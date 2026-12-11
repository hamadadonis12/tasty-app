<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The number customers may call a branch on (QA TL-029).
 *
 * Kept apart from contact_phone on purpose: that is the number drivers and
 * operations call, and an owner may not want it on the storefront. Empty
 * means no number is shown to customers. A nullable column with no default:
 * adding it does not rewrite the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('public_phone', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn('public_phone');
        });
    }
};
