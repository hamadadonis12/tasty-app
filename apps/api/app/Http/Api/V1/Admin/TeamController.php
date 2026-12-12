<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Accounts\AdminRoles;
use App\Application\Cities\AdminCityScope;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AdministratorRole;
use App\Models\City;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The console's Team page (tracker B1): who the administrators are, what
 * each may do and where, and the roles themselves.
 *
 * Everything here needs "Manage administrator accounts and permissions".
 * The rules (nobody gives what they do not hold, the last Super admin stays,
 * ready-made roles are fixed) live in AdminRoles, so the invitation on the
 * accounts endpoint follows them too. Stopping and restarting an
 * administrator uses the accounts endpoints (suspend, reinstate), which
 * refuse to stop the last Super admin.
 */
final class TeamController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly AdminRoles $roles,
        private readonly AdminCityScope $cities,
    ) {}

    /** Every administrator, with roles, cities, last sign-in and two-step login. */
    public function members(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdministratorManage);

        $admins = User::query()
            ->whereHas('roles', fn ($r) => $r->where('name', Role::TastyLifeAdmin->value))
            ->whereNull('account_deleted_at')
            ->with('roles')
            ->orderBy('name')
            ->get();

        $byRole = AdministratorRole::query()->get()->keyBy('role_id');
        $cities = $this->cities->citiesOf($admins->pluck('id')->map(fn ($id): int => (int) $id)->all());

        return ApiResponse::data($admins->map(function (User $admin) use ($byRole, $cities, $request): array {
            $roles = $admin->roles->map(fn ($r) => $byRole->get($r->getKey()))->filter()->values();

            return [
                'id' => $admin->public_id,
                'name' => $admin->name,
                'email' => $admin->email,
                'roles' => $roles->map(fn (AdministratorRole $r): array => [
                    'id' => $r->public_id,
                    'key' => $r->key,
                    'name' => $r->displayName(),
                ])->all(),
                // Empty: works in every city.
                'cities' => $cities[(int) $admin->id] ?? [],
                /**
                 * Null when they have never signed in (an invitation not yet accepted).
                 *
                 * @var string|null
                 */
                'last_sign_in_at' => $admin->last_login_at?->toIso8601String(),
                'two_factor_enabled' => $admin->hasTwoFactor(),
                'suspended' => $admin->isSuspended(),
                'is_you' => $admin->is($request->user()),
            ];
        })->values()->all());
    }

    /**
     * The roles, the permission checklist grouped by area with plain
     * descriptions, and the cities to choose from.
     */
    public function roles(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdministratorManage);

        $counts = $this->roles->memberCounts();
        $mine = $this->cities->cityIds($request->user());

        $areas = [];
        foreach (Permission::administrative() as $permission) {
            $areas[$permission->area()][] = [
                'name' => $permission->value,
                'description' => $permission->describe(),
                // Whether the reader may give it: only what they hold themselves.
                'grantable' => $request->user()->hasPermissionTo($permission->value),
            ];
        }

        return ApiResponse::data([
            'roles' => $this->roles->all()->map(fn (AdministratorRole $r): array => $this->role($r, $counts))->values()->all(),
            'areas' => collect($areas)->map(fn (array $permissions, string $area): array => [
                'area' => $area,
                'permissions' => $permissions,
            ])->values()->all(),
            // The cities the reader may give: theirs, or every active one.
            'cities' => City::query()
                ->when($mine !== null, fn ($q) => $q->whereIn('id', $mine ?? []))
                ->orderBy('name')
                ->get(['public_id', 'name'])
                ->map(fn (City $c): array => ['id' => (string) $c->public_id, 'name' => (string) $c->getAttribute('name')])
                ->values()->all(),
            // Limited to cities: may not give "every city".
            'limited_to_cities' => $mine !== null,
        ]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdministratorManage);
        $validated = $this->validateRole($request);

        $role = $this->roles->create($request->user(), trim($validated['name']), self::nullable($validated['description'] ?? null), $validated['permissions']);

        return ApiResponse::data($this->role($role, []), status: 201);
    }

    public function updateRole(Request $request, string $role): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdministratorManage);
        $validated = $this->validateRole($request);

        $updated = $this->roles->update($request->user(), $this->findRole($role), trim($validated['name']), self::nullable($validated['description'] ?? null), $validated['permissions']);

        return ApiResponse::data($this->role($updated, $this->roles->memberCounts()));
    }

    public function destroyRole(Request $request, string $role): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdministratorManage);

        $this->roles->delete($request->user(), $this->findRole($role));

        return ApiResponse::noContent();
    }

    /** Set an administrator's roles and cities at once. */
    public function updateAccess(Request $request, string $user): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdministratorManage);

        $validated = $request->validate([
            'roles' => ['present', 'array', 'max:20'],
            'roles.*' => ['uuid'],
            // Empty: every city.
            'cities' => ['present', 'array', 'max:50'],
            'cities.*' => ['uuid'],
        ]);

        $target = User::query()->where('public_id', $user)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $roles = AccountController::rolesFor($validated['roles']);
        $cities = $this->cities->idsFor($validated['cities'])
            ?? throw DomainException::of(ErrorCode::ValidationFailed, ['cities' => [__('One of these cities does not exist.')]]);

        $this->roles->setAccess($request->user(), $target, $roles, $cities);

        return ApiResponse::noContent();
    }

    /** @return array<string, mixed> */
    private function validateRole(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array', 'min:1', 'max:100'],
            'permissions.*' => ['string', 'max:100'],
        ]);
    }

    private function findRole(string $publicId): AdministratorRole
    {
        return AdministratorRole::query()->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /**
     * @param  array<int, int>  $counts
     * @return array<string, mixed>
     */
    private function role(AdministratorRole $role, array $counts): array
    {
        return [
            'id' => $role->public_id,
            'key' => $role->key,
            'name' => $role->displayName(),
            'description' => $role->displayDescription(),
            // Ready-made: shown, not edited.
            'system' => $role->is_system,
            'permissions' => $this->roles->permissionsOf($role),
            'members' => $counts[$role->id] ?? 0,
        ];
    }

    private static function nullable(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}
