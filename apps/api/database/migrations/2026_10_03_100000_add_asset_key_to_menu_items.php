<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A stable handle the apps can hang bundled artwork on.
 *
 * The Customer app ships photography for the demo catalogue and has to decide
 * which picture belongs to which menu row. Matching on the display name worked
 * until somebody fixed an apostrophe or translated a dish, at which point the
 * picture silently disappeared - a name is presentation, not an identity.
 *
 * Nullable, because a real restaurant uploading its own photography has no use
 * for one: an item with no asset key renders the image the restaurant
 * supplied, or no image at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table): void {
            $table->string('asset_key')->nullable()->after('name')->index();
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table): void {
            $table->dropColumn('asset_key');
        });
    }
};
