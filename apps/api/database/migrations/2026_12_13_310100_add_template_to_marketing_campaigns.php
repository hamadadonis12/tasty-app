<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Which ready-made campaign a campaign was made from (cart left, first-order
 * nudge, gone quiet, birthday, daily lunchtime offer), so Marketing can show
 * which ready-made ones are already added. App\Application\Notifications\
 * CampaignTemplates. A new nullable column: instant on a live table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_campaigns', function (Blueprint $table): void {
            $table->string('template', 32)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_campaigns', function (Blueprint $table): void {
            $table->dropIndex(['template']);
            $table->dropColumn('template');
        });
    }
};
