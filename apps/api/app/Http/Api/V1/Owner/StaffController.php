<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Accounts\PasswordSetup;
use App\Application\Audit\AuditLogger;
use App\Application\Realtime\RealtimeAudiences;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class StaffController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, string $restaurant): JsonResponse
    {
        $model = $this->restaurantFor($request, $restaurant);
        $this->authorizeStaff($request);

        $members = RestaurantUser::where('restaurant_id', $model->id)
            ->with(['user', 'branches'])
            ->get();

        return ApiResponse::data($members->map(fn (RestaurantUser $m): array => [
            // The person's random public id (audit G-160), not a running
            // number anyone could count through.
            'id' => $m->user?->getAttribute('public_id'),
            'name' => $m->user->name,
            'email' => $m->user->email,
            'role' => $m->role,
            'suspended' => $m->user->isSuspended(),
            // Whether they ever signed in, and when last: an invitation not
            // yet taken up can be sent again from the Staff page.
            'signed_in' => $m->user->last_login_at !== null,
            'last_active_at' => $m->user->last_login_at?->toIso8601String(),
            'branches' => $m->branches->map(fn (Branch $b): array => [
                'id' => $b->public_id, 'name' => $b->name,
            ])->values()->all(),
            // Empty means the whole restaurant, which is what an owner has.
            'covers_every_branch' => $m->coversEveryBranch(),
        ])->values()->all());
    }

    public function store(Request $request, string $restaurant): JsonResponse
    {
        // Access first (audit NF-004): the email check below answers whether
        // an address has an account, so only someone allowed to add staff to
        // this restaurant may ask it.
        $model = $this->restaurantFor($request, $restaurant);
        $this->authorizeStaff($request);

        // Lowercased before the uniqueness check, which compares exactly; the
        // database compares lower(email), so "Didier@" must be caught here.
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'role' => ['required', Rule::in(['staff'])],
            'branch_ids' => ['nullable', 'array', 'max:50'],
            'branch_ids.*' => ['uuid'],
        ], [
            // Neutral: says the address cannot be used, not whose it is.
            'email.unique' => __('This email address cannot be used for a new account.'),
        ]);

        /*
         * Only 'staff' can be created here.
         *
         * An owner adding another owner would let them grant themselves access
         * they were never given, and an owner creating an administrator would
         * be a straight privilege escalation. Both are administrative acts.
         */
        $membership = DB::transaction(function () use ($validated, $model, $request): RestaurantUser {
            $user = User::create([
                'name' => $validated['name'],
                'email' => mb_strtolower($validated['email']),
                // A random secret nobody holds. The account is unusable until
                // the emailed invitation is accepted, so no shared password is
                // ever minted or sent.
                'password' => Str::random(48),
            ]);

            $user->assignRole(Role::RestaurantStaff->value);

            $membership = RestaurantUser::create([
                'restaurant_id' => $model->id,
                'user_id' => $user->id,
                'role' => 'staff',
            ]);

            if (! empty($validated['branch_ids'])) {
                $membership->branches()->sync($this->ownBranchIds($request, $model->id, $validated['branch_ids']));
            }

            $this->audit->record(
                action: 'restaurant.staff.created',
                subject: $membership,
                actor: $request->user(),
                // The account, not its email address: the audit trail keeps
                // ids, and the address stays on the account (audit NF-051).
                after: ['user' => $user->public_id, 'role' => 'staff'],
            );

            return $membership;
        });

        $invited = app(PasswordSetup::class)->invite($membership->user, $request->user());

        return ApiResponse::data([
            'id' => $membership->user?->getAttribute('public_id'),
            'invitation_sent' => $invited,
        ], status: 201);
    }

    /**
     * Send a staff member's invitation again, when they have not signed in
     * yet (design: "Invitation sent · not signed in yet", Resend). The old
     * link stops working. Owners' invitations are TastyLife's to resend.
     */
    public function resendInvitation(Request $request, string $restaurant, string $member): JsonResponse
    {
        $model = $this->restaurantFor($request, $restaurant);
        $this->authorizeStaff($request);

        $membership = RestaurantUser::whereHas('user', fn ($q) => $q->where('public_id', $member))->where('restaurant_id', $model->id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if ($membership->role === 'owner') {
            throw DomainException::of(ErrorCode::Forbidden, [
                'hint' => __('Owner access is managed by TastyLife administrators.'),
            ]);
        }

        $sent = app(PasswordSetup::class)->resendInvitation($membership->user, $request->user());

        $this->audit->record(
            action: 'restaurant.staff.invitation_resent',
            subject: $membership,
            actor: $request->user(),
            after: ['user' => $membership->user?->getAttribute('public_id')],
        );

        return ApiResponse::data([
            'id' => $membership->user?->getAttribute('public_id'),
            'invitation_sent' => $sent,
        ]);
    }

    public function update(Request $request, string $restaurant, string $member): JsonResponse
    {
        $validated = $request->validate([
            'branch_ids' => ['present', 'array', 'max:50'],
            'branch_ids.*' => ['uuid'],
            // An empty branch list means every branch. That used to happen by
            // accident when the last branch was removed (audit G-145), so it
            // now has to be asked for explicitly.
            'all_branches' => ['sometimes', 'boolean'],
        ]);

        if ($validated['branch_ids'] === [] && ! ($validated['all_branches'] ?? false)) {
            throw ValidationException::withMessages([
                'branch_ids' => [__('Choose at least one branch, or give access to every branch.')],
            ]);
        }

        $model = $this->restaurantFor($request, $restaurant);
        $this->authorizeStaff($request);

        $membership = RestaurantUser::whereHas('user', fn ($q) => $q->where('public_id', $member))->where('restaurant_id', $model->id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if ($membership->role === 'owner') {
            throw DomainException::of(ErrorCode::Forbidden, [
                'hint' => __('Owner access is managed by TastyLife administrators.'),
            ]);
        }

        $before = $membership->branches->pluck('public_id')->all();

        $membership->branches()->sync($this->ownBranchIds($request, $model->id, $validated['branch_ids']));
        // A pivot change fires no model event (review L11).
        RealtimeAudiences::forget((int) $membership->user_id);

        $this->audit->record(
            action: 'restaurant.staff.scope_changed',
            subject: $membership,
            actor: $request->user(),
            before: ['branch_ids' => $before],
            after: ['branch_ids' => $validated['branch_ids']],
        );

        return $this->index($request, $restaurant);
    }

    public function destroy(Request $request, string $restaurant, string $member): JsonResponse
    {
        $model = $this->restaurantFor($request, $restaurant);
        $this->authorizeStaff($request);

        $membership = RestaurantUser::whereHas('user', fn ($q) => $q->where('public_id', $member))->where('restaurant_id', $model->id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if ($membership->role === 'owner') {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        /*
         * Removal takes the access with it (audit G-176). Deleting only the
         * membership left the person's staff role and their signed-in
         * sessions in place: a sacked cashier's open portal tab kept working
         * until the token expired. When this was their last restaurant, the
         * role goes and every session they hold is ended.
         */
        DB::transaction(function () use ($membership, $request): void {
            $user = User::query()->find($membership->user_id);

            $this->audit->record(
                action: 'restaurant.staff.removed',
                subject: $membership,
                actor: $request->user(),
                before: ['user_id' => $membership->user_id],
            );

            $membership->delete();

            $stillMember = RestaurantUser::query()->where('user_id', $membership->user_id)->exists();

            if ($user !== null && ! $stillMember) {
                $user->removeRole(Role::RestaurantStaff->value);
                $user->tokens()->delete();
            }
        });

        return ApiResponse::noContent();
    }

    /**
     * Translate public branch ids to rows, rejecting any that are not ours.
     *
     * Without this an owner could scope their staff to a branch belonging to
     * another restaurant simply by sending its id.
     *
     * @return array<int, int>
     */
    private function ownBranchIds(Request $request, int $restaurantId, array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        $branches = Branch::whereIn('public_id', $publicIds)->where('restaurant_id', $restaurantId)->get();

        if ($branches->count() !== count(array_unique($publicIds))) {
            throw DomainException::of(ErrorCode::NotFound, ['branch_ids' => __('One or more branches are not yours.')]);
        }

        return $branches->pluck('id')->all();
    }

    private function authorizeStaff(Request $request): void
    {
        if (! $request->user()->hasPermissionTo(Permission::OwnerStaffManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }
}
