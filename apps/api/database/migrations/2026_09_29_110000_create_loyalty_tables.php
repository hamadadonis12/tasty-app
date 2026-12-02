<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * An append-only ledger, not a balance column.
         *
         * A balance you can only read is a number nobody can explain. Every
         * movement here says why it happened and what it relates to, so
         * "where did my points go" has an answer, and a bug that awards twice
         * is visible as two rows rather than hidden in a total.
         */
        Schema::create('loyalty_entries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // earned | redeemed | reversed | adjustment | bonus
            $table->string('reason', 30);

            // Positive earns, negative spends. Integers: points are counted,
            // never fractional, and never a float.
            $table->integer('points');

            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['customer_id', 'occurred_at']);
        });

        /*
         * One earning per order, enforced by the database.
         *
         * A delivery that is retried, or a completion whose response was lost
         * and resent, must not pay twice - and a partial unique index is the
         * only version of that guarantee which survives two requests arriving
         * at the same moment.
         */
        DB::statement(<<<'SQL'
            create unique index one_earning_per_order
            on loyalty_entries (order_id)
            where reason = 'earned' and order_id is not null
        SQL);
    }

    public function down(): void
    {
        // Never deletes records to undo a schema change (audit NF-049).
        RefuseToDropData::unlessEmpty('loyalty_entries');

        Schema::dropIfExists('loyalty_entries');
    }
};
