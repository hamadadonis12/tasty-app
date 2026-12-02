<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Favourite restaurants, kept with the account (audit G-103). They lived
 * only in the phone's memory and were gone at the next launch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_favourites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->timestampsTz();
            $table->unique(['customer_id', 'restaurant_id']);
            $table->index('restaurant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_favourites');
    }
};
