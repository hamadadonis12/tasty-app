<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Whether anyone opened a driver's document (staging report, S7).
 *
 * A driver could be approved without anyone opening their ID, and the
 * document was then marked accepted by itself. Approving now needs each
 * waiting document to have been opened; these record the first time and by
 * whom (every opening is also in the audit log). Two nullable columns, no
 * default: no table rewrite, safe on a live database. Documents already on
 * file count as not opened, so they are looked at before an approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_documents', function (Blueprint $table): void {
            $table->timestampTz('opened_at')->nullable();
            $table->unsignedBigInteger('opened_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('driver_documents', function (Blueprint $table): void {
            $table->dropColumn(['opened_at', 'opened_by']);
        });
    }
};
