<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the customer app shows a restaurant while it is closed or busy, as
 * the restaurant chose on its Listing page (owner request): closed as a
 * message at the top or as a greyed page with a message; busy as a message
 * at the top or as a small badge by the name. The message at the top is
 * how the app showed both before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->string('closed_look', 16)->default('banner');
            $table->string('busy_look', 16)->default('banner');
        });
    }

    public function down(): void
    {
        Schema::table('restaurants', function (Blueprint $table): void {
            $table->dropColumn(['closed_look', 'busy_look']);
        });
    }
};
