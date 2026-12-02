<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Cancelling an order becomes its own permission, and every cancellation
 * carries a code the customer is shown in their own language (audit NF-026).
 *
 * The permission is created here rather than left to the seeder, so a
 * deploy that only migrates cannot leave the cancel button answering 500.
 * Owners get it; staff get it only if an owner grants it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('cancellation_code', 40)->nullable();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('owner.order.cancel', 'web');

        $owner = Role::where('name', 'restaurant_owner')->where('guard_name', 'web')->first();
        $owner?->givePermissionTo('owner.order.cancel');

        $admin = Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first();
        $admin?->givePermissionTo('owner.order.cancel');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('cancellation_code');
        });
    }
};
