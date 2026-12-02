<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Accounts\PasswordSetup;
use App\Application\Audit\AuditLogger;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stopping an account, and managing administrators (audit NF-006).
 *
 * Before this, a compromised or departing account could only be stopped by
 * editing the database: there was no suspend, no "sign out everywhere", no
 * way to reset someone's two-step login, and the "manage administrators"
 * permission was never used. Every action here is audited with a reason.
 *
 * Administrators need the administrator permission; everyone else needs the
 * owner-management one. Nobody can act on their own account here, so an
 * administrator cannot lock themselves out by mistake or clear their own
 * trail.
 */
final class AccountController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly AuditLogger $audit) {}

    /** Find accounts by email, phone or name. */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOwnerManage);

        $validated = $request->validate([
            'search' => ['required', 'string', 'min:3', 'max:120'],
        ]);

        $term = mb_strtolower(trim($validated['search']));

        $users = User::query()
            ->where(fn ($q) => $q
                ->where('email', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('phone', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhereRaw('lower(name) like ?', ['%'.addcslashes($term, '%_\\').'%']))
            ->orderBy('name')
            ->limit(25)
            ->get();

        return ApiResponse::data($users->map(fn (User $user): array => $this->summary($user))->values()->all());
    }

    public function suspend(Request $request, string $user): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $target = $this->target($request, $user);

        DB::transaction(function () use ($target, $request, $validated): void {
            $target->suspend($validated['reason'], $request->user());
            $this->endBrowserSessions($target);

            $this->audit->record(
                action: 'account.suspended',
                subject: $target,
                actor: $request->user(),
                reason: $validated['reason'],
            );
        });

        return ApiResponse::data($this->summary($target->fresh()));
    }

    public function reinstate(Request $request, string $user): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $target = $this->target($request, $user);

        DB::transaction(function () use ($target, $request, $validated): void {
            $target->reinstate();

            $this->audit->record(
                action: 'account.reinstated',
                subject: $target,
                actor: $request->user(),
                reason: $validated['reason'],
            );
        });

        return ApiResponse::data($this->summary($target->fresh()));
    }

    /** Every token and browser session of this account stops working now. */
    public function signOutEverywhere(Request $request, string $user): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $target = $this->target($request, $user);

        DB::transaction(function () use ($target, $request, $validated): void {
            $sessions = $target->tokens()->count();
            $target->tokens()->delete();
            $this->endBrowserSessions($target);

            $this->audit->record(
                action: 'account.signed_out_everywhere',
                subject: $target,
                actor: $request->user(),
                reason: $validated['reason'],
                after: ['tokens_revoked' => $sessions],
            );
        });

        return ApiResponse::noContent();
    }

    /**
     * Turn off someone's two-step login, so they can set it up again.
     *
     * For a person who lost their phone - or whose account had someone
     * else's authenticator attached (audit NF-005). Their sessions end too.
     */
    public function resetTwoFactor(Request $request, string $user): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $target = $this->target($request, $user);

        DB::transaction(function () use ($target, $request, $validated): void {
            $target->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_last_step' => null,
            ])->save();
            $target->tokens()->delete();
            $this->endBrowserSessions($target);

            $this->audit->record(
                action: 'account.two_factor_reset',
                subject: $target,
                actor: $request->user(),
                reason: $validated['reason'],
            );
        });

        return ApiResponse::noContent();
    }

    /** A new administrator, invited by email to choose a password. */
    public function storeAdministrator(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdministratorManage);

        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
        ]);

        $admin = DB::transaction(function () use ($validated, $request): User {
            $admin = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                // Unusable until the invitation is accepted.
                'password' => Str::random(48),
            ]);
            $admin->assignRole(Role::TastyLifeAdmin->value);

            $this->audit->record(
                action: 'account.administrator_created',
                subject: $admin,
                actor: $request->user(),
                after: ['email' => $admin->email],
            );

            return $admin;
        });

        $invited = app(PasswordSetup::class)->invite($admin, $request->user());

        return ApiResponse::data($this->summary($admin) + ['invitation_sent' => $invited], status: 201);
    }

    /** Take the administrator role away. The account itself remains. */
    public function removeAdministrator(Request $request, string $user): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $target = $this->target($request, $user);

        if (! $target->isAdmin()) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'user' => [__('This account is not an administrator.')],
            ]);
        }

        DB::transaction(function () use ($target, $request, $validated): void {
            $target->removeRole(Role::TastyLifeAdmin->value);
            $target->tokens()->delete();
            $this->endBrowserSessions($target);

            $this->audit->record(
                action: 'account.administrator_removed',
                subject: $target,
                actor: $request->user(),
                reason: $validated['reason'],
            );
        });

        return ApiResponse::noContent();
    }

    /**
     * The account an action is about, after checking who may act on it.
     */
    private function target(Request $request, string $publicId): User
    {
        $target = User::where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $this->requirePermission(
            $request,
            $target->isAdmin() ? Permission::AdminAdministratorManage : Permission::AdminOwnerManage,
        );

        if ($target->is($request->user())) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('You cannot do this to your own account.'));
        }

        return $target;
    }

    /** Portal sessions held server-side, for the web guard. */
    private function endBrowserSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
    }

    /** @return array<string, mixed> */
    private function summary(User $user): array
    {
        return [
            'id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->primaryRole()?->value,
            'suspended' => $user->isSuspended(),
            'suspended_reason' => $user->suspended_reason,
            'two_factor_enabled' => $user->hasTwoFactor(),
            'live_sessions' => $user->tokens()->count(),
        ];
    }
}
