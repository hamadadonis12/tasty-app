<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Accounts\AdminRoles;
use App\Application\Accounts\PasswordSetup;
use App\Application\Audit\AuditLogger;
use App\Application\Cities\AdminCityScope;
use App\Application\Monitoring\SentEmails;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AdministratorRole;
use App\Models\User;
use App\Support\Security\ContactMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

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

    /** Accounts whose phone and email are shown in full and found by any part. */
    private const STAFF_ROLES = [
        Role::TastyLifeAdmin->value,
        Role::RestaurantOwner->value,
        Role::RestaurantStaff->value,
        Role::Driver->value,
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /** Find accounts by email, phone or name. */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOwnerManage);

        $validated = $request->validate([
            'search' => ['required', 'string', 'min:3', 'max:120'],
        ]);

        $term = mb_strtolower(trim($validated['search']));

        $like = '%'.addcslashes($term, '%_\\').'%';

        /*
         * A driver's sign-in address is a placeholder; the one they gave is
         * on the driver as contact details (review L6). Searched and shown
         * too, so admins find drivers by the address they know (PR #53
         * review, finding 7).
         */
        $contactEmail = DB::table('drivers')->select('contact_email')->whereColumn('drivers.user_id', 'users.id')->limit(1);

        /*
         * A customer's phone number is matched whole, as on the customers
         * page (NF-169): part of a number, with the last four digits shown,
         * would let anyone rebuild it a digit at a time. Since numbers are
         * stored encrypted (G-71), staff and drivers are matched whole too:
         * only the keyed fingerprint of the whole number can be compared.
         */
        $phone = self::phoneIn($term);

        $users = User::query()
            ->select('users.*')
            ->addSelect(['contact_email' => $contactEmail])
            ->with('roles')
            ->where(fn ($q) => $q
                ->where('email', 'like', $like)
                ->when($phone !== null, fn ($p) => $p->orWhere(fn ($n) => $n->wherePhone($phone)))
                ->orWhereRaw('lower(name) like ?', [$like])
                ->orWhereExists(fn ($d) => $d->from('drivers')->whereColumn('drivers.user_id', 'users.id')
                    ->whereRaw('lower(contact_email) like ?', [$like])))
            ->orderBy('name')
            ->limit(25)
            ->get();

        return ApiResponse::data($users->map(fn (User $user): array => $this->summary($user))->values()->all());
    }

    public function suspend(Request $request, string $user): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $target = $this->target($request, $user);
        // Never the last one who can manage the team (tracker B1).
        app(AdminRoles::class)->refuseIfLastSuperAdmin($target);

        DB::transaction(function () use ($target, $request, $validated): void {
            $target->suspend($validated['reason'], $request->user());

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
            // Their roles and cities (tracker B1). Without roles the account
            // can sign in but do nothing until someone gives it one; no
            // cities means every city.
            'roles' => ['nullable', 'array', 'max:20'],
            'roles.*' => ['uuid'],
            'cities' => ['nullable', 'array', 'max:50'],
            'cities.*' => ['uuid'],
        ]);

        $roles = self::rolesFor($validated['roles'] ?? []);
        $cities = app(AdminCityScope::class)->idsFor($validated['cities'] ?? [])
            ?? throw DomainException::of(ErrorCode::ValidationFailed, ['cities' => [__('One of these cities does not exist.')]]);

        $admin = DB::transaction(function () use ($validated, $request, $roles, $cities): User {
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

            // The same rules as changing them later: nobody gives what they
            // do not hold, or cities beyond their own.
            app(AdminRoles::class)->setAccess($request->user(), $admin, $roles, $cities, invitation: true);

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
            // Their administrator roles and cities go with it (tracker B1);
            // never the last Super admin.
            app(AdminRoles::class)->revokeAll($target);
            $target->removeRole(Role::TastyLifeAdmin->value);
            $target->tokens()->delete();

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
    /**
     * Send an owner's, a staff member's or an administrator's invitation
     * again (staging report, finding 2). The old link stops working.
     */
    public function resendInvitation(Request $request, string $user): JsonResponse
    {
        $target = $this->target($request, $user);

        $sent = app(PasswordSetup::class)->resendInvitation($target, $request->user());

        return ApiResponse::data([
            'id' => $target->public_id,
            'invitation_sent' => $sent,
            // False when the server has no mail service (finding 1).
            'mail_delivers' => SentEmails::mailStatus()['delivers'],
        ]);
    }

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

        // Nobody acts on an administrator who holds more than they do, or
        // works in cities they do not (security review).
        if ($target->isAdmin()) {
            /** @var User $actor */
            $actor = $request->user();
            app(AdminRoles::class)->assertMayActOn($actor, $target);
        }

        // Its owner deleted it: nothing more is done to it (NF-166). It is
        // already suspended, signed out and anonymised.
        if ($target->isDeleted()) {
            throw DomainException::of(ErrorCode::AccountDeleted);
        }

        return $target;
    }

    /**
     * Administrator roles by public id, refusing an unknown one.
     *
     * @param  list<string>  $publicIds
     * @return list<AdministratorRole>
     */
    public static function rolesFor(array $publicIds): array
    {
        $publicIds = array_values(array_unique($publicIds));
        $roles = AdministratorRole::query()->whereIn('public_id', $publicIds)->get()->all();

        if (count($roles) !== count($publicIds)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['roles' => [__('One of these roles does not exist.')]]);
        }

        return array_values($roles);
    }

    /** The search as a whole phone number (E.164), or null when it is not one. */
    private static function phoneIn(string $term): ?string
    {
        if (preg_match('/^\+?[\d\s().-]+$/', $term) !== 1 || strlen((string) preg_replace('/\D/', '', $term)) < 6) {
            return null;
        }

        try {
            return PhoneNumber::parse($term)->e164;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function summary(User $user): array
    {
        $role = $user->primaryRole();

        // A customer's phone and email are masked here as in every list
        // (NF-169); the customer's own page shows them in full, audited.
        $masked = ! in_array($role?->value, self::STAFF_ROLES, true);
        $email = self::realEmail((string) $user->email);

        return [
            'id' => $user->public_id,
            'name' => $user->name,
            // Null for an address nobody can receive mail at (a driver's or
            // a customer's placeholder). Masked for a customer.
            'email' => $masked ? ContactMask::email($email) : $email,
            /**
             * For a driver, the email given when applying. Never verified.
             *
             * @var string|null
             */
            'contact_email' => $user->getAttribute('contact_email'),
            // Masked for a customer: "••••••••4567".
            'phone' => $masked ? ContactMask::phone($user->phone) : $user->phone,
            /**
             * Whether the phone and email above are masked (a customer's).
             */
            'contact_masked' => $masked,
            'role' => $role?->value,
            'suspended' => $user->isSuspended(),
            'suspended_reason' => $user->suspended_reason,
            // Deleted by its owner: shown as such, and no action applies.
            'deleted' => $user->isDeleted(),
            'two_factor_enabled' => $user->hasTwoFactor(),
            'live_sessions' => $user->tokens()->count(),
        ];
    }

    private static function realEmail(string $email): ?string
    {
        return $email === '' || str_ends_with($email, '.invalid') || str_ends_with($email, '@customers.tastylife.local') ? null : $email;
    }
}
