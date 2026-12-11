<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A customer's dietary preferences and allergies (TL-005): codes from
 * App\Domain\Customers\DietaryPreference and App\Domain\Menus\Allergen.
 *
 * Two columns with a constant default: PostgreSQL adds them without
 * rewriting the table, so this is safe on a live database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->jsonb('dietary_preferences')->default('[]');
            $table->jsonb('avoid_allergens')->default('[]');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['dietary_preferences', 'avoid_allergens']);
        });
    }
};
