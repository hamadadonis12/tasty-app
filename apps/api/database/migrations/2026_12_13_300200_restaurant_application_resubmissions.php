<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A second application from the same email (staging report, finding 8).
 *
 * The applicant was told "Application received" and the second form was
 * thrown away, so administrators never saw it. Now it is kept on the open
 * application: when it came and what it said, so the reviewer sees both.
 * Two nullable columns with no default: no table rewrite, safe on a live
 * database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_applications', function (Blueprint $table): void {
            $table->jsonb('resubmissions')->nullable();
            $table->timestampTz('resubmitted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_applications', function (Blueprint $table): void {
            $table->dropColumn(['resubmissions', 'resubmitted_at']);
        });
    }
};
