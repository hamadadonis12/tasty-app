<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Accounts\PasswordSetup;
use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Domain\Accounts\Role;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RestaurantApplication;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A restaurant joining TastyLife without a developer (audit G-120).
 *
 * 1. The restaurant applies on a public form.
 * 2. An administrator reviews it. Approving creates the restaurant, pending,
 *    and the owner's account, and sends the owner the same invitation every
 *    owner gets (PasswordSetup) - nobody types or sends a password.
 * 3. The owner signs in and works through a setup checklist: profile, first
 *    branch, opening hours, menu. When it is complete they ask to go live.
 * 4. An administrator switches the restaurant on; that refuses while the
 *    checklist is incomplete, so a restaurant cannot open with no menu.
 */
final class RestaurantOnboarding
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CityDirectory $cities,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public function apply(array $details, ?string $ip): RestaurantApplication
    {
        $email = mb_strtolower(trim((string) $details['email']));

        // One open application per email: a second submission is the same
        // application, not a second row for an administrator to read. What
        // it said is kept on that application, so the reviewer sees it
        // (staging report, finding 8); it used to be thrown away.
        $open = RestaurantApplication::query()
            ->where('email', $email)
            ->where('status', 'submitted')
            ->first();

        if ($open !== null) {
            return $this->addResubmission($open, $details);
        }

        return RestaurantApplication::create([
            'restaurant_name' => trim((string) $details['restaurant_name']),
            'contact_name' => trim((string) $details['contact_name']),
            'email' => $email,
            'phone' => trim((string) $details['phone']),
            'city' => trim((string) $details['city']),
            'address' => trim((string) $details['address']),
            'cuisine' => isset($details['cuisine']) ? trim((string) $details['cuisine']) : null,
            'branch_count' => (int) ($details['branch_count'] ?? 1),
            'message' => $details['message'] ?? null,
            'status' => 'submitted',
            'ip_address' => $ip,
        ]);
    }

    /** At most this many later forms are kept on one application. */
    private const MAX_RESUBMISSIONS = 10;

    /**
     * @param  array<string, mixed>  $details
     */
    private function addResubmission(RestaurantApplication $open, array $details): RestaurantApplication
    {
        $entry = [
            'at' => now()->toIso8601String(),
            'restaurant_name' => trim((string) ($details['restaurant_name'] ?? '')),
            'contact_name' => trim((string) ($details['contact_name'] ?? '')),
            'phone' => trim((string) ($details['phone'] ?? '')),
            'city' => trim((string) ($details['city'] ?? '')),
            'address' => trim((string) ($details['address'] ?? '')),
            'cuisine' => isset($details['cuisine']) ? trim((string) $details['cuisine']) : null,
            'branch_count' => (int) ($details['branch_count'] ?? 1),
            'message' => $details['message'] ?? null,
        ];

        $kept = array_slice([...($open->resubmissions ?? []), $entry], -self::MAX_RESUBMISSIONS);

        $open->forceFill(['resubmissions' => $kept, 'resubmitted_at' => now()])->save();

        return $open;
    }

    /**
     * Approve: the restaurant (pending) and its owner, invited.
     *
     * @return array{application: RestaurantApplication, invitation_sent: bool}
     */
    public function approve(RestaurantApplication $application, User $actor, ?string $note): array
    {
        if ($application->status !== 'submitted') {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('This application has already been decided.'),
            ]);
        }

        if (User::query()->whereRaw('lower(email) = ?', [mb_strtolower($application->email)])->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'email' => [__('An account already uses this email. Invite the owner from the restaurant page instead.')],
            ]);
        }

        /*
         * The city typed in the application, when it is one TastyLife runs
         * in; otherwise the default city (audit G-117). The restaurant prices
         * in its city's currency. An administrator can still move it.
         */
        $city = $this->cities->named($application->city) ?? $this->cities->default();

        $owner = DB::transaction(function () use ($application, $actor, $note, $city): User {
            $restaurant = Restaurant::create([
                'name' => $application->restaurant_name,
                'slug' => $this->slugFor($application->restaurant_name),
                'cuisine' => $application->cuisine,
                'status' => RestaurantStatus::Pending,
                'city_id' => $city->getKey(),
                'currency' => (string) $city->getAttribute('currency'),
            ]);

            $owner = User::create([
                'name' => $application->contact_name,
                'email' => mb_strtolower($application->email),
                // Unusable until the invitation is accepted.
                'password' => Str::random(48),
            ]);
            $owner->assignRole(Role::RestaurantOwner->value);

            RestaurantUser::create([
                'restaurant_id' => $restaurant->id,
                'user_id' => $owner->id,
                'role' => 'owner',
            ]);

            $application->forceFill([
                'status' => 'approved',
                'decision_reason' => $note,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'restaurant_id' => $restaurant->id,
            ])->save();

            $this->audit->record('restaurant.application.approved', $application, $actor, $note, after: [
                'restaurant' => $restaurant->name,
                'city' => (string) $city->getAttribute('code'),
                'owner_email' => $owner->email,
            ]);

            return $owner;
        });

        // After the commit, like every invitation: a failed send never rolls
        // back the account, and the console is told honestly.
        $sent = app(PasswordSetup::class)->invite($owner, $actor);

        return ['application' => $application->fresh() ?? $application, 'invitation_sent' => $sent];
    }

    public function reject(RestaurantApplication $application, User $actor, string $reason): RestaurantApplication
    {
        if ($application->status !== 'submitted') {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('This application has already been decided.'),
            ]);
        }

        return DB::transaction(function () use ($application, $actor, $reason): RestaurantApplication {
            $application->forceFill([
                'status' => 'rejected',
                'decision_reason' => $reason,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ])->save();

            $this->audit->record('restaurant.application.rejected', $application, $actor, $reason);

            return $application;
        });
    }

    /**
     * The setup checklist the owner works through.
     *
     * @return array{ready: bool, submitted_at: ?string, steps: array<int, array{key: string, done: bool}>}
     */
    public function checklist(Restaurant $restaurant): array
    {
        $branchIds = Branch::query()->where('restaurant_id', $restaurant->id)->pluck('id');
        // Dishes not removed, in a category not removed. The number goes out
        // with the step, so the page can say "7 dishes" beside it (S9).
        $dishes = MenuItem::query()
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $restaurant->id)->whereNull('deleted_at'))
            ->count();

        $steps = [
            ['key' => 'profile', 'done' => trim((string) $restaurant->description) !== ''],
            ['key' => 'branch', 'done' => $branchIds->isNotEmpty()],
            // Every branch needs hours, or it is never open.
            ['key' => 'hours', 'done' => $branchIds->isNotEmpty() && $branchIds->every(
                fn (int $id): bool => BranchHour::query()->where('branch_id', $id)->exists()
            )],
            ['key' => 'menu', 'done' => $dishes > 0, 'count' => $dishes],
            // Papers approved, contract accepted, payout account verified (close-out A5).
            ['key' => 'compliance', 'done' => app(RestaurantKyc::class)->readyToGoLive($restaurant)],
        ];

        return [
            'ready' => collect($steps)->every(fn (array $step): bool => $step['done']),
            'submitted_at' => $restaurant->getAttribute('setup_submitted_at')?->toIso8601String(),
            'steps' => $steps,
        ];
    }

    /**
     * The first branch as the application described it, until the owner
     * adds one (staging report, finding 9).
     *
     * Approving does not create the branch itself: the application has an
     * address but no position on a map, and a branch placed at the city
     * centre would send drivers to the wrong place (the problem found in
     * report items P6 and R2). The owner adds it in Setup, with these details
     * already filled in, and places it on the map.
     *
     * @return array{name: string, address: string, city: string, branch_count: int}|null
     */
    public function firstBranchFromApplication(Restaurant $restaurant): ?array
    {
        if (Branch::query()->where('restaurant_id', $restaurant->id)->exists()) {
            return null;
        }

        $application = RestaurantApplication::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('status', 'approved')
            ->latest('decided_at')
            ->first();

        if ($application === null) {
            return null;
        }

        return [
            'name' => $application->city !== '' ? $application->city : $application->restaurant_name,
            'address' => $application->address,
            'city' => $application->city,
            'branch_count' => $application->branch_count,
        ];
    }

    /**
     * The setup steps still to do, as one plain sentence (staging report,
     * finding 12): the refusal used to end with "profile branch hours menu
     * compliance", the steps' codes.
     *
     * @param  array{steps: array<int, array{key: string, done: bool}>}  $checklist
     */
    public static function missingSentence(array $checklist): string
    {
        $words = collect($checklist['steps'])->where('done', false)->pluck('key')
            ->map(fn (string $key): string => match ($key) {
                'profile' => __('a description of the restaurant'),
                'branch' => __('a branch'),
                'hours' => __('opening hours for every branch'),
                'menu' => __('at least one dish'),
                'compliance' => __('approved papers, the accepted contract and a checked payout account'),
                default => $key,
            })->values()->all();

        return __('This restaurant has not finished its setup yet. Still missing: :steps.', ['steps' => implode(', ', $words)]);
    }

    /** The owner says setup is done and asks to go live. */
    public function submitForReview(Restaurant $restaurant, User $owner): array
    {
        $checklist = $this->checklist($restaurant);

        if (! $checklist['ready']) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'checklist' => [self::missingSentence($checklist)],
                'missing' => collect($checklist['steps'])->where('done', false)->pluck('key')->values()->all(),
            ]);
        }

        if ($restaurant->getAttribute('status') !== RestaurantStatus::Pending) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('This restaurant is already live.'),
            ]);
        }

        $restaurant->forceFill(['setup_submitted_at' => now()])->save();
        $this->audit->record('restaurant.setup_submitted', $restaurant, $owner);

        return $this->checklist($restaurant->fresh() ?? $restaurant);
    }

    private function slugFor(string $name): string
    {
        $base = Str::slug($name) ?: 'restaurant';
        $slug = $base;
        $n = 2;

        while (Restaurant::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }
}
