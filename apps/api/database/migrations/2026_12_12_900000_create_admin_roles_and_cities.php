<?php

declare(strict_types=1);

use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Permission as PermissionEnum;
use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Administrator roles and cities (tracker B1).
 *
 * Until now the "tastylife_admin" account type carried every administrative
 * permission, so every administrator could do everything. From here:
 *
 * - admin_roles: the console's description of each administrator role. The
 *   permissions themselves stay where the permission checks already read
 *   them (the permission package's roles and role_has_permissions), under a
 *   role named "admin:<key>". The eight ready-made roles (AdminRole) are
 *   marked is_system and cannot be edited; teams add their own.
 * - admin_cities: the cities an administrator is limited to. None means
 *   every city. A city an administrator is limited to cannot be deleted
 *   (restrict), so a deleted city can never quietly widen what they see.
 *
 * Nothing breaks: every existing administrator is given Super admin, which
 * holds everything the account type held, before the account type loses its
 * permissions. Accounts given single permissions keep them.
 *
 * New, empty tables, and a few hundred rows of permission data at most:
 * nothing here locks a busy table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_roles', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('role_id')->unique()->constrained('roles')->cascadeOnDelete();
            // "super_admin" for a ready-made role, "custom_..." for a team's own.
            $table->string('key', 60)->unique();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->boolean('is_system')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('created_by');
        });

        Schema::create('admin_cities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->nullable();

            $table->unique(['user_id', 'city_id']);
            $table->index('city_id');
            $table->index('added_by');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionEnum::cases() as $permission) {
            Permission::findOrCreate($permission->value, 'web');
        }

        $accountType = Role::findOrCreate('tastylife_admin', 'web');
        // Whatever the account type held, including a permission another
        // change gave it that this code does not know yet.
        $held = $accountType->permissions()->pluck('name')->all();
        $now = now();

        foreach (AdminRole::cases() as $role) {
            $names = array_map(fn (PermissionEnum $p): string => $p->value, $role->permissions());
            if ($role === AdminRole::SuperAdmin) {
                $names = array_values(array_unique([...$names, ...$held]));
            }

            $model = Role::findOrCreate($role->roleName(), 'web');
            $model->syncPermissions($names);

            DB::table('admin_roles')->insertOrIgnore([
                'public_id' => (string) Str::uuid(),
                'role_id' => $model->getKey(),
                'key' => $role->value,
                // The English name; the console shows the translated one.
                'name' => $role->label(),
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $super = Role::findByName(AdminRole::SuperAdmin->roleName(), 'web');

        // Every administrator today becomes a Super admin...
        DB::statement(
            'insert into model_has_roles (role_id, model_type, model_id)
             select ?, model_type, model_id from model_has_roles where role_id = ?
             on conflict do nothing',
            [$super->getKey(), $accountType->getKey()],
        );

        // ...and only then does the account type stop granting anything.
        DB::table('role_has_permissions')->where('role_id', $accountType->getKey())->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Rolling back gives every administrator everything again. If anyone
        // has been limited to cities or given a team's own role since, that
        // would widen their access without anyone deciding it: refuse.
        RefuseToDropData::unlessEmpty('admin_cities');
        if (Schema::hasTable('admin_roles') && DB::table('admin_roles')->where('is_system', false)->exists()) {
            throw new RuntimeException('Rolling back would give every holder of a custom administrator role every permission. Remove the custom roles first.');
        }
        if (Schema::hasTable('admin_roles') && DB::table('model_has_roles')
            ->join('admin_roles', 'admin_roles.role_id', '=', 'model_has_roles.role_id')
            ->where('admin_roles.key', '!=', AdminRole::SuperAdmin->value)->exists()) {
            throw new RuntimeException('Rolling back would give every administrator with a limited role every permission. Make them Super admin, or remove them, first.');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $accountType = Role::findOrCreate('tastylife_admin', 'web');
        $super = Role::where('name', AdminRole::SuperAdmin->roleName())->where('guard_name', 'web')->first();
        $accountType->givePermissionTo(
            $super?->permissions()->pluck('name')->all()
                ?? array_map(fn (PermissionEnum $p): string => $p->value, PermissionEnum::administrative())
        );

        // Deleting the roles removes who held them and what they held.
        Role::query()->where('name', 'like', AdminRole::PREFIX.'%')->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->delete());

        Schema::dropIfExists('admin_cities');
        Schema::dropIfExists('admin_roles');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
