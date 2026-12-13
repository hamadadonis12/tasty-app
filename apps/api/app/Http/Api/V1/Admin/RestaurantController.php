<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Accounts\PasswordSetup;
use App\Application\Audit\AuditLogger;
use App\Application\Monitoring\SentEmails;
use App\Application\Restaurants\AdminRestaurantSearch;
use App\Application\Restaurants\BranchSchedule;
use App\Application\Restaurants\RestaurantImages;
use App\Application\Restaurants\RestaurantOnboarding;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Restaurants\CommissionInForce;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class RestaurantController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly BranchSchedule $schedule,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);

        $validated = $request->validate(AdminRestaurantSearch::rules() + [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            // Live restaurants with no commission rule in force (QA S2):
            // the finance page's warning.
            'missing_commission' => ['nullable', 'boolean'],
        ]);

        $withCommission = app(CommissionInForce::class)->restaurantIds();

        // Shared with the restaurants download (G-129).
        // Only the administrator's cities (tracker B1): a restaurant belongs
        // to the city it is registered in.
        $restaurants = $this->inAdminCities(app(AdminRestaurantSearch::class)->query($validated), 'city_id')
            ->when($request->boolean('missing_commission'), fn ($q) => $q->where('status', RestaurantStatus::Active->value)->whereNotIn('id', $withCommission))
            ->with(['branches', 'members.user'])
            ->orderBy('name')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $restaurants->setCollection($restaurants->getCollection()->map(fn (Restaurant $r): array => $this->payload($r) + [
            'has_commission' => in_array((int) $r->id, $withCommission, true),
        ]));

        return ApiResponse::paginated($restaurants);
    }

    public function show(Request $request, string $restaurant): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);

        return ApiResponse::data($this->payload($this->find($restaurant), detailed: true));
    }

    /**
     * Approve, suspend or close, with a reason.
     *
     * Going live (or back live) needs a commission rule in force (QA S2):
     * finance's rule, or the one an accepted contract made. Without it every
     * order earns TastyLife nothing.
     */
    public function changeStatus(Request $request, string $restaurant): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantStatus);

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_map(fn ($s) => $s->value, RestaurantStatus::cases()))],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $model = $this->find($restaurant);
        $target = RestaurantStatus::from($validated['status']);
        $reason = trim((string) ($validated['reason'] ?? ''));

        // Suspension and closure take a business off the platform, so the
        // decision has to carry a recorded reason.
        if ($target->requiresReason() && $reason === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                // One sentence per status: splicing the status in read "a reason
                // is required to suspended a restaurant", and could not be
                // translated at all.
                'reason' => [match ($target->value) {
                    'suspended' => __('A reason is required to suspend a restaurant.'),
                    'closed' => __('A reason is required to close a restaurant.'),
                    default => __('A reason is required for this change.'),
                }],
            ]);
        }

        $before = $model->getAttribute('status');
        assert($before instanceof RestaurantStatus);

        // Only the moves that make sense (audit G-176). Asking for the status
        // it already has is not an error and changes nothing.
        if ($before !== $target && ! $before->canMoveTo($target)) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'from' => $before->value,
                'to' => $target->value,
                'allowed' => array_map(fn (RestaurantStatus $s): string => $s->value, $before->allowedNext()),
            ]);
        }

        if ($before === $target) {
            return ApiResponse::data($this->payload($model, detailed: true));
        }

        // A new restaurant opens only once its setup is complete (G-120):
        // switching on a restaurant with no branch, hours or menu would list
        // a shop nobody can order from.
        if ($before === RestaurantStatus::Pending && $target === RestaurantStatus::Active) {
            $checklist = app(RestaurantOnboarding::class)->checklist($model);

            if (! $checklist['ready']) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'status' => [RestaurantOnboarding::missingSentence($checklist)],
                    // The steps' codes, for a screen that ticks them off;
                    // the sentence above is what a person reads.
                    'missing' => collect($checklist['steps'])->where('done', false)->pluck('key')->values()->all(),
                ]);
            }
        }

        if ($target === RestaurantStatus::Active && ! app(CommissionInForce::class)->has((int) $model->id)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'status' => [__('Set this restaurant\'s commission on the finance page before it goes live.')],
                'missing' => ['commission'],
            ]);
        }

        DB::transaction(function () use ($model, $target, $reason, $request, $before): void {
            $model->forceFill([
                'status' => $target,
                'status_reason' => $reason === '' ? null : $reason,
            ])->save();

            $this->audit->record(
                action: 'restaurant.status.'.$target->value,
                subject: $model,
                actor: $request->user(),
                reason: $reason === '' ? null : $reason,
                before: ['status' => $before->value],
                after: ['status' => $target->value],
            );
        });

        return ApiResponse::data($this->payload($model->fresh(), detailed: true));
    }

    public function storeOwner(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOwnerManage);

        // Lowercased before the uniqueness check, which compares exactly; the

        // database compares lower(email), so "Didier@" must be caught here.

        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'restaurant_id' => ['required', 'uuid'],
        ]);

        $restaurant = $this->find($validated['restaurant_id']);

        $membership = DB::transaction(function () use ($validated, $restaurant, $request): RestaurantUser {
            $user = User::create([
                'name' => $validated['name'],
                'email' => mb_strtolower($validated['email']),
                // Unusable until the invitation is accepted. No shared
                // secret is ever minted or sent.
                'password' => Str::random(48),
            ]);
            $user->assignRole(Role::RestaurantOwner->value);

            $membership = RestaurantUser::create([
                'restaurant_id' => $restaurant->id,
                'user_id' => $user->id,
                'role' => 'owner',
            ]);

            $this->audit->record(
                action: 'restaurant.owner.created',
                subject: $membership,
                actor: $request->user(),
                after: ['email' => $user->email, 'restaurant' => $restaurant->name],
            );

            return $membership;
        });

        // After the commit, so a failed send never rolls back the account -
        // and reported honestly, so the console does not say "invited" when
        // nobody was. The owner can still use "forgot password" either way.
        $invited = app(PasswordSetup::class)->invite($membership->user, $request->user());

        return ApiResponse::data([
            'id' => $membership->id,
            'invitation_sent' => $invited,
            // False when the server has no mail service: the email was only
            // written to the log (staging report, finding 1).
            'mail_delivers' => SentEmails::mailStatus()['delivers'],
        ], status: 201);
    }

    /**
     * TastyLife decides automatic acceptance for a branch (restaurant ops,
     * item 3): forced on, forced off, or (null) left to the owner again.
     * The owner's own choice is kept underneath and is not changed.
     */
    public function autoAccept(Request $request, string $branch): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);

        $validated = $request->validate([
            'override' => ['present', 'nullable', Rule::in(['on', 'off'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $model = $this->inAdminCities(Branch::where('public_id', $branch), 'city_id')->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $before = ['override' => $model->getAttribute('auto_accept_override'), 'note' => $model->getAttribute('auto_accept_override_note')];

        $model->forceFill([
            'auto_accept_override' => $validated['override'],
            'auto_accept_override_note' => $validated['override'] === null ? null : ($validated['note'] ?? null),
        ])->save();

        $after = ['override' => $model->getAttribute('auto_accept_override'), 'note' => $model->getAttribute('auto_accept_override_note')];
        $this->audit->record('branch.auto_accept_overridden', $model, $request->user(), $validated['note'] ?? null, before: $before, after: $after);

        return ApiResponse::data([
            'branch_id' => (string) $model->public_id,
            'enabled' => $model->autoAcceptsOrders(),
            'owner_choice' => (bool) $model->getAttribute('auto_accept'),
            ...$after,
        ]);
    }

    private function find(string $publicId): Restaurant
    {
        return $this->inAdminCities(Restaurant::where('public_id', $publicId), 'city_id')
            ->with(['branches', 'members.user'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function payload(Restaurant $restaurant, bool $detailed = false): array
    {
        $payload = [
            'id' => $restaurant->public_id,
            'name' => $restaurant->name,
            'slug' => $restaurant->slug,
            'status' => $restaurant->status->value,
            'status_reason' => $restaurant->status_reason,
            'is_orderable' => $restaurant->isOrderable(),
            'branch_count' => $restaurant->branches->count(),
            // Where the status may go next (G-176), so the console offers
            // only those.
            'allowed_statuses' => $restaurant->getAttribute('status') instanceof RestaurantStatus
                ? array_map(fn (RestaurantStatus $s): string => $s->value, $restaurant->getAttribute('status')->allowedNext())
                : [],
            // The owner asked to go live (G-120).
            'setup_submitted_at' => $restaurant->getAttribute('setup_submitted_at')?->toIso8601String(),
        ]
            // Cover photo and logo (RestaurantImageController changes them).
            + array_intersect_key(RestaurantImages::present($restaurant), ['cover_url' => true, 'logo_url' => true]);

        if (! $detailed) {
            return $payload;
        }

        /** @var array<string, CarbonImmutable> $invitations */
        $invitations = DB::table((string) config('auth.passwords.invites.table', 'account_invitation_tokens'))
            ->whereIn(DB::raw('lower(email)'), $restaurant->members->map(fn (RestaurantUser $m): string => mb_strtolower((string) $m->user->email))->all())
            ->get(['email', 'created_at'])
            ->mapWithKeys(fn (object $row): array => [mb_strtolower((string) $row->email) => CarbonImmutable::parse((string) $row->created_at)])
            ->all();

        return $payload + [
            'setup' => app(RestaurantOnboarding::class)->checklist($restaurant),
            // Needed before it may go live (QA S2).
            'has_commission' => app(CommissionInForce::class)->has((int) $restaurant->id),
            'branches' => $restaurant->branches->map(fn ($b): array => [
                'id' => $b->public_id,
                'name' => $b->name,
                'address' => $b->address,
                'status' => $b->status,
                'h3_cell' => $b->h3_cell,
                'timezone' => $b->timezone,
                'is_open' => $this->schedule->isOpen($b),
                'next_opening_at' => $this->schedule->nextOpeningAt($b)?->toIso8601String(),
                // Automatic acceptance and who decided it (restaurant ops, item 3).
                'auto_accept' => [
                    'enabled' => $b->autoAcceptsOrders(),
                    'owner_choice' => (bool) $b->getAttribute('auto_accept'),
                    'override' => $b->getAttribute('auto_accept_override'),
                    'note' => $b->getAttribute('auto_accept_override_note'),
                ],
            ])->values()->all(),

            'members' => $restaurant->members->map(function (RestaurantUser $m) use ($invitations): array {
                $invited = $invitations[mb_strtolower((string) $m->user->email)] ?? null;

                return [
                    // The account, for "Resend invitation" (staging report, finding 2).
                    'user_id' => $m->user->public_id,
                    'name' => $m->user->name,
                    'email' => $m->user->email,
                    'role' => $m->role,
                    'suspended' => $m->user->isSuspended(),
                    // Never signed in: still waiting on the invitation.
                    'has_signed_in' => $m->user->last_login_at !== null,
                    // When the latest invitation link was made, and whether
                    // it has run out (three days).
                    'invitation_sent_at' => $invited?->toIso8601String(),
                    'invitation_expired' => $invited !== null && $invited->lt(now()->subMinutes((int) config('auth.passwords.invites.expire', 4320))),
                ];
            })->values()->all(),
        ];
    }
}
