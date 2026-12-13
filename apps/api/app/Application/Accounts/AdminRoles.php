<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\AdminCityScope;
use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Permission as PermissionEnum;
use App\Domain\Accounts\Role as AccountType;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AdministratorRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Administrator roles, and who holds which (tracker B1).
 *
 * The rules, each with a test:
 *
 *  - Nobody gives what they do not have. Giving or taking away a role, or
 *    writing a role's permissions, needs every permission in it, so an
 *    administrator who may manage the team cannot make themselves (or a
 *    friend) a Super admin.
 *  - Nobody limited to cities can widen anyone beyond their own cities.
 *  - A Super admin cannot take Super admin away from themselves, and the
 *    last active Super admin cannot lose it, be stopped or be removed - the
 *    platform is never left with nobody who can fix the team.
 *  - The ready-made roles cannot be edited or deleted; a team's own role can
 *    be deleted only once nobody holds it.
 *  - Every change is in the audit log with what it was before and after.
 */
final class AdminRoles
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AdminCityScope $cities,
    ) {}

    /**
     * Write the ready-made roles and their permissions (RolesAndPermissionsSeeder).
     * Super admin gets any permission added since.
     */
    public function syncSystemRoles(): void
    {
        foreach (AdminRole::cases() as $system) {
            $role = Role::findOrCreate($system->roleName(), 'web');
            $role->syncPermissions(array_map(fn (PermissionEnum $p): string => $p->value, $system->permissions()));

            AdministratorRole::query()->firstOrCreate(
                ['key' => $system->value],
                // The English name; the console shows the reader's language.
                ['role_id' => $role->getKey(), 'name' => $system->label('en'), 'is_system' => true],
            );
        }
    }

    /** @return Collection<int, AdministratorRole> ready-made roles first, in their order, then the team's own by name */
    public function all(): Collection
    {
        $order = array_flip(array_map(fn (AdminRole $r): string => $r->value, AdminRole::cases()));

        return AdministratorRole::query()->with('role.permissions')->get()
            ->sortBy(fn (AdministratorRole $r): string => $r->is_system
                ? sprintf('0-%02d', $order[$r->key] ?? 99)
                : '1-'.mb_strtolower($r->name))
            ->values();
    }

    /** @return list<string> the permissions a role holds */
    public function permissionsOf(AdministratorRole $role): array
    {
        /** @var Role $model */
        $model = $role->role;

        return $model->permissions->pluck('name')->map(fn ($n): string => (string) $n)->sort()->values()->all();
    }

    /** @return array<int, int> role id => how many administrators hold it */
    public function memberCounts(): array
    {
        return DB::table('model_has_roles')
            ->join('admin_roles', 'admin_roles.role_id', '=', 'model_has_roles.role_id')
            ->groupBy('admin_roles.id')
            ->selectRaw('admin_roles.id, count(*) as members')
            ->pluck('members', 'admin_roles.id')
            ->map(fn ($n): int => (int) $n)
            ->all();
    }

    /** @return list<AdministratorRole> the roles an administrator holds */
    public function rolesOf(User $user): array
    {
        $ids = $user->roles()->pluck('roles.id')->all();

        return AdministratorRole::query()->whereIn('role_id', $ids)->get()->all();
    }

    /**
     * A team's own role.
     *
     * @param  list<string>  $permissions
     */
    public function create(User $actor, string $name, ?string $description, array $permissions): AdministratorRole
    {
        $permissions = $this->checkedPermissions($actor, $permissions);
        $this->refuseTakenName($name);

        $created = DB::transaction(function () use ($actor, $name, $description, $permissions): AdministratorRole {
            $key = 'custom_'.Str::lower(Str::random(12));
            $role = Role::create(['name' => AdminRole::PREFIX.$key, 'guard_name' => 'web']);
            $role->syncPermissions($permissions);

            $created = AdministratorRole::query()->create([
                'role_id' => $role->getKey(),
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'is_system' => false,
                'created_by' => $actor->getKey(),
            ]);

            $this->audit->record('admin_role.created', $created, $actor, after: [
                'name' => $name, 'permissions' => $permissions,
            ]);

            return $created;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $created;
    }

    /** @param  list<string>  $permissions */
    public function update(User $actor, AdministratorRole $role, string $name, ?string $description, array $permissions): AdministratorRole
    {
        $this->refuseSystem($role);
        $before = $this->permissionsOf($role);
        // Taking a permission away from a role's holders is giving in reverse.
        $this->checkedPermissions($actor, $before);
        $permissions = $this->checkedPermissions($actor, $permissions);
        $this->refuseTakenName($name, $role);

        DB::transaction(function () use ($actor, $role, $name, $description, $permissions, $before): void {
            $beforeName = $role->name;
            $role->forceFill(['name' => $name, 'description' => $description])->save();
            /** @var Role $model */
            $model = $role->role;
            $model->syncPermissions($permissions);

            $this->audit->record('admin_role.updated', $role, $actor,
                before: ['name' => $beforeName, 'permissions' => $before],
                after: ['name' => $name, 'permissions' => $permissions],
            );
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $role->fresh() ?? $role;
    }

    public function delete(User $actor, AdministratorRole $role): void
    {
        $this->refuseSystem($role);
        $this->checkedPermissions($actor, $this->permissionsOf($role));

        $members = $this->memberCounts()[$role->id] ?? 0;
        if ($members > 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'role' => [trans_choice('{1} One administrator holds this role. Give them another role first.|[2,*] :count administrators hold this role. Give them another role first.', $members, ['count' => $members])],
            ]);
        }

        DB::transaction(function () use ($actor, $role): void {
            $this->audit->record('admin_role.deleted', $role, $actor, before: [
                'name' => $role->name, 'permissions' => $this->permissionsOf($role),
            ]);
            /** @var Role $model */
            $model = $role->role;
            $role->delete();
            $model->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Set an administrator's roles and cities. No cities means every city.
     *
     * @param  list<AdministratorRole>  $roles
     * @param  list<int>  $cityIds
     */
    public function setAccess(User $actor, User $target, array $roles, array $cityIds, bool $invitation = false): void
    {
        if (! $target->isAdmin() || $target->isDeleted()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['user' => [__('This account is not an administrator.')]]);
        }

        $current = $this->rolesOf($target);
        $currentKeys = array_map(fn (AdministratorRole $r): string => $r->key, $current);
        $newKeys = array_values(array_unique(array_map(fn (AdministratorRole $r): string => $r->key, $roles)));

        // Every role given or taken away: the person changing it must hold all of it.
        foreach ([...$current, ...$roles] as $role) {
            if (in_array($role->key, $currentKeys, true) !== in_array($role->key, $newKeys, true)) {
                $this->checkedPermissions($actor, $this->permissionsOf($role), forRole: $role);
            }
        }

        $super = AdminRole::SuperAdmin->value;
        $losesSuper = in_array($super, $currentKeys, true) && ! in_array($super, $newKeys, true);
        if ($losesSuper && $target->is($actor)) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('You cannot take Super admin away from yourself. Ask another Super admin.'));
        }
        if ($losesSuper) {
            $this->refuseIfLastSuperAdmin($target);
        }

        $currentCities = $this->cities->cityIds($target) ?? [];
        $this->checkCities($actor, $target, $currentCities, $cityIds, $invitation);

        $cityIds = array_values(array_unique($cityIds));
        sort($cityIds);

        DB::transaction(function () use ($actor, $target, $roles, $cityIds, $currentKeys, $newKeys, $currentCities): void {
            $keep = $target->getRoleNames()->map(fn ($n): string => (string) $n)
                ->reject(fn (string $n): bool => str_starts_with($n, AdminRole::PREFIX))->values()->all();
            $target->syncRoles([...$keep, ...array_map(fn (AdministratorRole $r): string => AdminRole::PREFIX.$r->key, $roles)]);
            $this->cities->limit($target, $cityIds, $actor);

            sort($currentKeys);
            sort($newKeys);
            if ($currentKeys !== $newKeys || $currentCities !== $cityIds) {
                $this->audit->record('admin.access_changed', $target, $actor,
                    before: ['roles' => $currentKeys, 'city_ids' => $currentCities],
                    after: ['roles' => $newKeys, 'city_ids' => $cityIds],
                );
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Take every administrator role and city away, when someone stops being an administrator. */
    public function revokeAll(User $target): void
    {
        $this->refuseIfLastSuperAdmin($target);

        foreach ($target->getRoleNames() as $name) {
            if (str_starts_with((string) $name, AdminRole::PREFIX)) {
                $target->removeRole((string) $name);
            }
        }

        $this->cities->limit($target, [], null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Refuse when this person is the only active Super admin: stopping them,
     * removing them or taking the role away would leave nobody able to
     * manage the team.
     */
    public function refuseIfLastSuperAdmin(User $target): void
    {
        if (! $this->isSuperAdmin($target)) {
            return;
        }

        $others = User::query()
            ->whereKeyNot($target->getKey())
            ->whereNull('suspended_at')
            ->whereNull('account_deleted_at')
            ->whereHas('roles', fn ($r) => $r->where('name', AdminRole::SuperAdmin->roleName()))
            ->whereHas('roles', fn ($r) => $r->where('name', AccountType::TastyLifeAdmin->value))
            ->exists();

        if (! $others) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('This is the last active Super admin. Make someone else Super admin first.'));
        }
    }

    /**
     * Refuse when the actor reaches less far than the administrator they act
     * on (security review): stopping them, signing them out, resetting their
     * two-factor or taking the administrator role away. The same rule as
     * changing their roles and cities in setAccess() - an administrator who
     * holds "manage administrators" through a custom role could otherwise
     * strip or stop a Super admin through these other doors.
     */
    public function assertMayActOn(User $actor, User $target): void
    {
        $theirs = $target->getAllPermissions()->pluck('name')
            ->map(fn ($n): string => (string) $n)
            ->filter(fn (string $n): bool => PermissionEnum::tryFrom($n)?->isAdministrative() ?? false)
            ->values()->all();

        $missing = array_values(array_filter($theirs, fn (string $n): bool => ! $actor->hasPermissionTo($n)));
        if ($missing !== []) {
            throw DomainException::of(
                ErrorCode::Forbidden,
                ['missing_permissions' => $missing],
                __('This administrator holds permissions you do not. Ask someone who holds all of them.'),
            );
        }

        $mine = $this->cities->cityIds($actor);
        $current = $this->cities->cityIds($target);
        if ($mine !== null && ($current === null || array_diff($current, $mine) !== [])) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('This administrator works in cities you do not. Ask someone who works in all of them.'));
        }
    }

    public function isSuperAdmin(User $user): bool
    {
        return $user->hasRole(AdminRole::SuperAdmin->roleName());
    }

    /**
     * Permission names, each known and administrative, and each held by the actor.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function checkedPermissions(User $actor, array $names, ?AdministratorRole $forRole = null): array
    {
        $names = array_values(array_unique($names));
        sort($names);

        foreach ($names as $name) {
            $permission = PermissionEnum::tryFrom($name);
            if ($permission === null || ! $permission->isAdministrative()) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['permissions' => [__('Unknown permission: :name', ['name' => $name])]]);
            }
        }

        // Each exists in the permission table, even on a database seeded
        // before it was added.
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $missing = array_values(array_filter($names, fn (string $n): bool => ! $actor->hasPermissionTo($n)));
        if ($missing !== []) {
            throw DomainException::of(
                ErrorCode::Forbidden,
                ['missing_permissions' => $missing],
                $forRole === null
                    ? __('You can only give permissions you hold yourself.')
                    : __('You can only give or take away the role ":role" if you hold every permission in it yourself.', ['role' => $forRole->displayName()]),
            );
        }

        return $names;
    }

    /**
     * @param  list<int>  $current
     * @param  list<int>  $wanted
     */
    private function checkCities(User $actor, User $target, array $current, array $wanted, bool $invitation): void
    {
        $mine = $this->cities->cityIds($actor);
        if ($mine === null) {
            return;
        }

        $message = __('You work in some cities only, so you can only give the cities you work in.');

        // "Every city" is wider than any list.
        if ($wanted === [] || array_diff($wanted, $mine) !== []) {
            throw DomainException::of(ErrorCode::Forbidden, message: $message);
        }

        // Someone who reaches further than you is not yours to change.
        if (! $invitation && ! $target->is($actor) && ($current === [] || array_diff($current, $mine) !== [])) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('This administrator works in cities you do not. Ask someone who works in all of them.'));
        }
    }

    private function refuseSystem(AdministratorRole $role): void
    {
        if ($role->is_system) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('Ready-made roles cannot be changed. Make your own role instead.'));
        }
    }

    private function refuseTakenName(string $name, ?AdministratorRole $except = null): void
    {
        $lower = mb_strtolower(trim($name));
        $taken = AdministratorRole::query()
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except?->getKey()))
            ->get()
            ->contains(fn (AdministratorRole $r): bool => mb_strtolower($r->name) === $lower || mb_strtolower($r->displayName()) === $lower);

        if ($taken) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['name' => [__('A role with this name already exists.')]]);
        }
    }
}
