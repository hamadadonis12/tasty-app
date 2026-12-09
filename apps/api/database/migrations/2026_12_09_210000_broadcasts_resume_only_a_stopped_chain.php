<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A message to many people is resumed only when it really stopped (PR #60
 * review, tracker NF-165).
 *
 * - broadcasts.generation: which chain of batches is the live one. Resuming
 *   starts the next generation; a batch of an older chain stops when it
 *   sees it, and its failure no longer marks the message failed.
 * - broadcasts.progress_at: when a batch last moved the message on (or it
 *   was sent or resumed). "Stalled" means no progress for a while
 *   (config broadcasts.stalled_after_minutes), not "started long ago".
 * - user_notifications.pushed_at: this person's push was handed over. A
 *   batch cut short by a crash is sent again from the same place; the people
 *   it had already pushed to are not pushed to a second time.
 *
 * All three are nullable or have a constant default: adding them is instant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table): void {
            $table->unsignedInteger('generation')->default(0);
            $table->timestampTz('progress_at')->nullable();
        });

        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->timestampTz('pushed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->dropColumn('pushed_at');
        });

        Schema::table('broadcasts', function (Blueprint $table): void {
            $table->dropColumn(['generation', 'progress_at']);
        });
    }
};
