<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Restaurant;
use App\Models\RestaurantPayoutAccount;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where a restaurant is paid (close-out A5), with the same rules as a
 * driver's payout account (Drivers\PayoutAccounts, G-121):
 *
 * - the number is encrypted at rest and shown masked everywhere but on the
 *   checking administrator's screen ("Orange Money ••• 4521");
 * - every change is a new record, in the audit log, and the owners are told
 *   by email at once, so a change they did not make is noticed;
 * - an administrator with the finance permission verifies it before use;
 * - it is not used for a payout until 24 hours after the change, even once
 *   verified. Until then the previous verified account stays in use.
 */
final class RestaurantPayoutAccounts
{
    /**
     * Mobile money networks in the DRC. The same list as drivers'; kept here
     * because the restaurant side may not call the drivers' module.
     */
    public const NETWORKS = [
        'mpesa' => 'M-Pesa',
        'orange_money' => 'Orange Money',
        'airtel_money' => 'Airtel Money',
        'afrimoney' => 'Afrimoney',
    ];

    public const HOLD_HOURS = 24;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The owner gives a new payout account. It replaces one still waiting
     * for review; the account in use stays in use until this one is verified
     * and its 24 hours have passed.
     *
     * @param  array<string, mixed>  $input  method, network, phone, holder_name, bank_name, account_number
     */
    public function submit(Restaurant $restaurant, User $owner, array $input, RestaurantKyc $kyc): RestaurantPayoutAccount
    {
        [$method, $network, $details, $label] = self::normalise($input);

        $account = DB::transaction(function () use ($restaurant, $owner, $method, $network, $details, $label): RestaurantPayoutAccount {
            Restaurant::query()->whereKey($restaurant->id)->lockForUpdate()->first();
            $replaced = RestaurantPayoutAccount::query()
                ->where('restaurant_id', $restaurant->id)
                ->where('status', 'pending')
                ->get();
            foreach ($replaced as $old) {
                $old->forceFill(['status' => 'withdrawn'])->save();
            }

            $account = RestaurantPayoutAccount::create([
                'restaurant_id' => $restaurant->id,
                'method' => $method,
                'network' => $network,
                'details' => $details,
                'label' => $label,
                'status' => 'pending',
                'submitted_by_user_id' => $owner->id,
                'submitted_at' => now(),
                'usable_from' => now()->addHours(self::HOLD_HOURS),
            ]);

            $this->audit->record('restaurant.payout_account.submitted', $account, $owner,
                before: ['in_use' => $this->inUse($restaurant)?->label, 'withdrawn' => $replaced->pluck('label')->all()],
                after: ['label' => $label, 'method' => $method],
            );

            return $account;
        });

        // Every owner, not only the one who made it: a change made from a
        // stolen session is seen by the others.
        $kyc->notifyOwners($restaurant, EventBus::translatable('Payout account changed'), [
            EventBus::translatable('The payout account of :restaurant was changed to :label by :who.'),
            EventBus::translatable('Payments go to it once TastyLife has checked it, at the earliest in 24 hours. If nobody at your restaurant made this change, call TastyLife support now.'),
        ], ['label' => $label, 'who' => (string) $owner->name]);

        return $account;
    }

    public function verify(RestaurantPayoutAccount $account, User $actor): RestaurantPayoutAccount
    {
        return DB::transaction(function () use ($account, $actor): RestaurantPayoutAccount {
            $locked = RestaurantPayoutAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            self::mustBePending($locked);

            $locked->forceFill([
                'status' => 'verified',
                'verified_at' => now(),
                'verified_by_user_id' => $actor->id,
            ])->save();

            $this->audit->record('restaurant.payout_account.verified', $locked, $actor,
                before: ['status' => 'pending'],
                after: ['status' => 'verified', 'label' => $locked->label, 'usable_from' => $locked->usable_from->toIso8601String()],
            );

            return $locked;
        });
    }

    public function reject(RestaurantPayoutAccount $account, User $actor, string $reason, RestaurantKyc $kyc): RestaurantPayoutAccount
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reason' => [__('Say why the account is refused.')]]);
        }

        $rejected = DB::transaction(function () use ($account, $actor, $reason): RestaurantPayoutAccount {
            $locked = RestaurantPayoutAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            self::mustBePending($locked);

            $locked->forceFill([
                'status' => 'rejected',
                'rejected_at' => now(),
                'rejected_by_user_id' => $actor->id,
                'rejection_reason' => $reason,
            ])->save();

            $this->audit->record('restaurant.payout_account.rejected', $locked, $actor, $reason,
                before: ['status' => 'pending'],
                after: ['status' => 'rejected', 'label' => $locked->label],
            );

            return $locked;
        });

        $restaurant = Restaurant::query()->find($rejected->restaurant_id);
        if ($restaurant !== null) {
            $kyc->notifyOwners($restaurant, EventBus::translatable('Payout account not accepted'), [
                EventBus::translatable('TastyLife could not confirm :label.'),
                EventBus::translatable('Reason: :reason'),
                EventBus::translatable('Check the details and enter them again on the Compliance page.'),
            ], ['label' => $rejected->label, 'reason' => $reason]);
        }

        return $rejected;
    }

    /** The account a payout goes to now: verified, past its 24 hours, the newest such. */
    public function inUse(Restaurant|int $restaurant, ?CarbonInterface $at = null): ?RestaurantPayoutAccount
    {
        return RestaurantPayoutAccount::query()
            ->where('restaurant_id', $restaurant instanceof Restaurant ? $restaurant->id : $restaurant)
            ->where('status', 'verified')
            ->where('usable_from', '<=', $at ?? now())
            ->orderByDesc('usable_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Verified, in use or still in its 24 hours: enough to go live. The hold
     * is about not paying a fresh change; it says nothing against the
     * restaurant opening.
     */
    public function hasVerified(Restaurant $restaurant): bool
    {
        return RestaurantPayoutAccount::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('status', 'verified')
            ->exists();
    }

    /** A change not yet in use: waiting for review, or verified and still in its 24 hours. */
    public function waiting(Restaurant $restaurant): ?RestaurantPayoutAccount
    {
        $inUse = $this->inUse($restaurant);

        return RestaurantPayoutAccount::query()
            ->where('restaurant_id', $restaurant->id)
            ->where(fn ($q) => $q->where('status', 'pending')
                ->orWhere(fn ($q) => $q->where('status', 'verified')->where('usable_from', '>', now())))
            ->when($inUse !== null, fn ($q) => $q->whereKeyNot($inUse?->id))
            ->orderByDesc('id')
            ->first();
    }

    /** @return Collection<int, RestaurantPayoutAccount> newest first */
    public function history(Restaurant $restaurant): Collection
    {
        return RestaurantPayoutAccount::query()->where('restaurant_id', $restaurant->id)->orderByDesc('id')->get();
    }

    /**
     * The full details, for the administrator who checks them. Every look is
     * in the audit log.
     *
     * @return array<string, string>
     */
    public function reveal(RestaurantPayoutAccount $account, User $viewer): array
    {
        $this->audit->record('restaurant.payout_account.viewed', $account, $viewer, after: ['label' => $account->label]);

        return array_map('strval', (array) $account->details);
    }

    public function stateOf(RestaurantPayoutAccount $account, ?RestaurantPayoutAccount $inUse): string
    {
        return match (true) {
            $inUse !== null && $account->is($inUse) => 'in_use',
            $account->status === 'verified' && $account->usable_from->isFuture() => 'verified_waiting',
            $account->status === 'verified' => 'superseded',
            default => (string) $account->status,
        };
    }

    /**
     * What the owner's page shows: masked labels only.
     *
     * @return array<string, mixed>
     */
    public function summary(Restaurant $restaurant): array
    {
        $inUse = $this->inUse($restaurant);
        $waiting = $this->waiting($restaurant);
        $lastRejected = RestaurantPayoutAccount::query()->where('restaurant_id', $restaurant->id)
            ->where('status', 'rejected')
            ->where('rejected_at', '>', $waiting->submitted_at ?? $inUse->usable_from ?? now()->subYears(10))
            ->latest('rejected_at')->first();

        return [
            'verified' => $this->hasVerified($restaurant),
            'in_use' => $inUse === null ? null : $this->present($inUse, $inUse),
            'waiting' => $waiting === null ? null : $this->present($waiting, $inUse),
            'rejected' => $lastRejected === null ? null : $this->present($lastRejected, $inUse),
            'networks' => collect(self::NETWORKS)
                ->map(fn (string $name, string $code): array => ['code' => $code, 'name' => $name])
                ->values()->all(),
            'hold_hours' => self::HOLD_HOURS,
        ];
    }

    /** @return array<string, mixed> */
    public function present(RestaurantPayoutAccount $account, ?RestaurantPayoutAccount $inUse): array
    {
        return [
            'id' => $account->public_id,
            'method' => $account->method,
            'network' => $account->network,
            'label' => $account->label,
            'status' => $account->status,
            'state' => $this->stateOf($account, $inUse),
            'submitted_at' => $account->submitted_at->toIso8601String(),
            'verified_at' => $account->verified_at?->toIso8601String(),
            'usable_from' => $account->usable_from->toIso8601String(),
            'rejected_at' => $account->rejected_at?->toIso8601String(),
            'rejection_reason' => $account->rejection_reason,
        ];
    }

    private static function mustBePending(RestaurantPayoutAccount $account): void
    {
        if ($account->status !== 'pending') {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'from' => $account->status,
                'hint' => 'already_reviewed',
            ], __('This payout account has already been reviewed or replaced.'));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: ?string, 2: array<string, string>, 3: string}
     */
    private static function normalise(array $input): array
    {
        $method = (string) ($input['method'] ?? '');
        $holder = trim((string) ($input['holder_name'] ?? ''));

        if ($holder === '' || mb_strlen($holder) > 120) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['holder_name' => [__('Enter the name the account is in.')]]);
        }

        if ($method === 'mobile_money') {
            $network = (string) ($input['network'] ?? '');
            if (! array_key_exists($network, self::NETWORKS)) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['network' => [__('Choose the mobile money network.')]]);
            }

            $phone = PhoneNumber::parse((string) ($input['phone'] ?? ''));

            return [$method, $network, ['phone' => $phone->e164, 'holder_name' => $holder],
                self::NETWORKS[$network].' ••• '.substr($phone->e164, -4)];
        }

        if ($method === 'bank') {
            $bank = trim((string) ($input['bank_name'] ?? ''));
            $number = strtoupper(preg_replace('/[\s-]/', '', (string) ($input['account_number'] ?? '')) ?? '');

            if ($bank === '' || mb_strlen($bank) > 80) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['bank_name' => [__('Enter the name of the bank.')]]);
            }
            if (preg_match('/^[A-Z0-9]{6,34}$/', $number) !== 1) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['account_number' => [__('Enter the account number: 6 to 34 letters and digits.')]]);
            }

            return [$method, null, ['bank_name' => $bank, 'account_number' => $number, 'holder_name' => $holder],
                mb_substr($bank, 0, 40).' ••• '.substr($number, -4)];
        }

        throw DomainException::of(ErrorCode::ValidationFailed, ['method' => [__('Choose mobile money or a bank account.')]]);
    }
}
