<?php

declare(strict_types=1);

namespace App\Application\Promotions;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Application\Settings\PlatformSettings;
use App\Domain\Promotions\OfferKind;
use App\Domain\Promotions\OfferReview;
use App\Domain\Promotions\OfferScope;
use App\Domain\Promotions\PromotionState;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Offer;
use App\Models\Restaurant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Creating and steering restaurant offers (restaurant portal, "Offers").
 *
 * The life of an offer is the life of an Explore promotion (PromotionState):
 * scheduled until its start, active, paused and resumed, stopped early by the
 * owner, or expired at its end. On top of that, when administrators ask to
 * approve offers first (a console setting), a new offer or a change to what
 * one gives waits as "pending" until one approves or rejects it. Pausing and
 * ending never wait: taking money off less often is always allowed.
 *
 * Every change is audited.
 */
final class OfferService
{
    public const SETTINGS_KEY = 'offers';

    /** The fields that change what the customer gets: editing one asks for review again. */
    private const TERMS = ['kind', 'percent_bps', 'amount_minor', 'max_discount_minor', 'buy_quantity', 'get_quantity',
        'scope', 'target_ids', 'min_subtotal_minor', 'schedule', 'starts_at', 'ends_at', 'branch_id'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PlatformSettings $settings,
    ) {}

    /** @return array{require_approval: bool} */
    public function settings(): array
    {
        $values = $this->settings->get(self::SETTINGS_KEY, ['require_approval' => (bool) config('offers.require_approval', false)]);

        return ['require_approval' => (bool) ($values['require_approval'] ?? false)];
    }

    /** @return array{require_approval: bool} */
    public function changeSettings(bool $requireApproval, User $actor): array
    {
        $this->settings->put(self::SETTINGS_KEY, ['require_approval' => (bool) config('offers.require_approval', false)],
            ['require_approval' => $requireApproval], $actor);

        return $this->settings();
    }

    /**
     * @param  array<string, mixed>  $input  validated by the controller
     */
    public function create(Restaurant $restaurant, array $input, User $actor): Offer
    {
        return DB::transaction(function () use ($restaurant, $input, $actor): Offer {
            // Locked so two owners saving at once cannot pass the limit together.
            Restaurant::whereKey($restaurant->getKey())->lockForUpdate()->first();

            $open = Offer::where('restaurant_id', $restaurant->getKey())
                ->whereNotIn('state', [PromotionState::Stopped->value, PromotionState::Expired->value])->count();
            $max = (int) config('offers.max_open_per_restaurant', 20);
            if ($open >= $max) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'offer' => [__('A restaurant can have at most :count offers running or planned. End one first.', ['count' => $max])],
                ]);
            }

            $attributes = $this->attributes($restaurant, $input);
            $review = $this->settings()['require_approval'] ? OfferReview::Pending : OfferReview::Approved;
            $startsNow = CarbonImmutable::parse($attributes['starts_at'])->lte(now());

            $offer = Offer::create($attributes + [
                'restaurant_id' => $restaurant->getKey(),
                'state' => $review === OfferReview::Approved && $startsNow ? PromotionState::Active : PromotionState::Scheduled,
                'review_status' => $review,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->audit->record('offer.created', $offer, $actor, null, null, $this->auditable($offer));
            DB::afterCommit(fn () => app(CatalogueCache::class)->bump());

            return $offer->fresh() ?? $offer;
        });
    }

    /**
     * An unsaved offer from the form, for the preview of what customers will
     * read. Checked exactly as saving would check it.
     *
     * @param  array<string, mixed>  $input
     */
    public function draft(Restaurant $restaurant, array $input): Offer
    {
        $offer = new Offer($this->attributes($restaurant, $input));
        $offer->setAttribute('restaurant_id', $restaurant->getKey());

        return $offer;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Offer $offer, array $input, User $actor): Offer
    {
        return DB::transaction(function () use ($offer, $input, $actor): Offer {
            $offer = Offer::whereKey($offer->getKey())->lockForUpdate()->firstOrFail();
            $state = $offer->getAttribute('state');

            if ($state instanceof PromotionState && $state->isTerminal()) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'state' => [__('This offer has ended and can no longer be changed. Create a new one.')],
                ]);
            }

            $restaurant = Restaurant::withTrashed()->findOrFail($offer->getAttribute('restaurant_id'));
            $before = $this->auditable($offer);
            $attributes = $this->attributes($restaurant, $input + $this->currentInput($offer));
            $offer->fill($attributes);

            $termsChanged = array_intersect(array_keys($offer->getDirty()), self::TERMS) !== [];
            if ($termsChanged && $this->settings()['require_approval']) {
                $offer->setAttribute('review_status', OfferReview::Pending);
                $offer->setAttribute('review_note', null);
            }

            $offer->setAttribute('updated_by', $actor->id);
            $offer->save();

            $this->audit->record('offer.updated', $offer, $actor, null, $before, $this->auditable($offer));
            DB::afterCommit(fn () => app(CatalogueCache::class)->bump());

            return $offer->fresh() ?? $offer;
        });
    }

    /** Pause, resume or end: "paused", "active" or "stopped". */
    public function changeState(Offer $offer, PromotionState $to, User $actor): Offer
    {
        return DB::transaction(function () use ($offer, $to, $actor): Offer {
            $offer = Offer::whereKey($offer->getKey())->lockForUpdate()->firstOrFail();
            /** @var PromotionState $from */
            $from = $offer->getAttribute('state');

            if ($from === $to) {
                return $offer;
            }

            if (! in_array($to, [PromotionState::Paused, PromotionState::Active, PromotionState::Stopped], true) || ! $from->canTransitionTo($to)) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'state' => [__('A :from offer cannot become :to.', ['from' => mb_strtolower($from->label()), 'to' => mb_strtolower($to->label())])],
                ]);
            }

            $offer->forceFill(['state' => $to, 'updated_by' => $actor->id])->save();
            $this->audit->record('offer.state_changed', $offer, $actor, null, ['state' => $from->value], ['state' => $to->value]);
            DB::afterCommit(fn () => app(CatalogueCache::class)->bump());

            return $offer;
        });
    }

    /** An administrator approves or rejects a waiting offer. */
    public function review(Offer $offer, bool $approve, ?string $note, User $admin): Offer
    {
        return DB::transaction(function () use ($offer, $approve, $note, $admin): Offer {
            $offer = Offer::whereKey($offer->getKey())->lockForUpdate()->firstOrFail();

            if ($offer->getAttribute('review_status') !== OfferReview::Pending) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'review' => [__('This offer is not waiting for a review.')],
                ]);
            }

            $state = $offer->getAttribute('state');
            $offer->forceFill([
                'review_status' => $approve ? OfferReview::Approved : OfferReview::Rejected,
                'review_note' => $note,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                // Approved and already started: live at once.
                'state' => $approve && $state === PromotionState::Scheduled && $offer->getAttribute('starts_at')->lte(now())
                    ? PromotionState::Active : $state,
            ])->save();

            $this->audit->record($approve ? 'offer.approved' : 'offer.rejected', $offer, $admin, $note);
            DB::afterCommit(fn () => app(CatalogueCache::class)->bump());

            return $offer;
        });
    }

    /**
     * Start offers whose start has come, end those whose end has passed.
     * Run with the promotions on a schedule; checkout checks the dates
     * itself too, so a late run never gives a discount that has ended.
     *
     * @return array{activated: int, expired: int}
     */
    public function reconcileSchedules(): array
    {
        $activated = 0;
        foreach (Offer::where('state', PromotionState::Scheduled->value)
            ->where('review_status', OfferReview::Approved->value)
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->get() as $offer) {
            $offer->forceFill(['state' => PromotionState::Active])->save();
            $this->audit->record('offer.started_on_schedule', $offer, null, 'offer_start_reached',
                ['state' => PromotionState::Scheduled->value], ['state' => PromotionState::Active->value]);
            $activated++;
        }

        $expired = 0;
        foreach (Offer::whereIn('state', [PromotionState::Scheduled->value, PromotionState::Active->value, PromotionState::Paused->value])
            ->whereNotNull('ends_at')->where('ends_at', '<=', now())->get() as $offer) {
            $before = $offer->getAttribute('state');
            $offer->forceFill(['state' => PromotionState::Expired])->save();
            $this->audit->record('offer.ended_on_schedule', $offer, null, 'offer_end_reached',
                ['state' => $before instanceof PromotionState ? $before->value : (string) $before], ['state' => PromotionState::Expired->value]);
            $expired++;
        }

        if ($activated + $expired > 0) {
            app(CatalogueCache::class)->bump();
        }

        return ['activated' => $activated, 'expired' => $expired];
    }

    /**
     * Turn the controller's input into columns, checking what only the
     * database can tell: the branch and the dishes or categories belong to
     * this restaurant, and the amounts make sense together.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function attributes(Restaurant $restaurant, array $input): array
    {
        $kind = OfferKind::from((string) $input['kind']);
        $scope = $kind === OfferKind::FreeDelivery ? OfferScope::Menu : OfferScope::from((string) ($input['scope'] ?? 'menu'));
        $errors = [];

        $branchId = null;
        if (! empty($input['branch_id'])) {
            $branch = Branch::where('public_id', $input['branch_id'])->where('restaurant_id', $restaurant->getKey())->first();
            $branch === null ? $errors['branch_id'] = [__('Choose one of your branches.')] : $branchId = (int) $branch->getKey();
        }

        $targets = [];
        $ids = array_values(array_unique(array_map('strval', (array) ($input['target_ids'] ?? []))));
        if ($scope !== OfferScope::Menu) {
            $found = $scope === OfferScope::Items
                ? MenuItem::whereIn('public_id', $ids)->whereHas('category', fn ($q) => $q->where('restaurant_id', $restaurant->getKey()))->pluck('id')
                : MenuCategory::whereIn('public_id', $ids)->where('restaurant_id', $restaurant->getKey())->pluck('id');
            $targets = $found->map(fn ($id): int => (int) $id)->sort()->values()->all();

            if ($ids === [] || count($targets) !== count($ids)) {
                $errors['target_ids'] = [$scope === OfferScope::Items ? __('Choose dishes from your own menu.') : __('Choose categories from your own menu.')];
            }
        }

        $percent = $kind === OfferKind::Percent ? (int) ($input['percent_bps'] ?? 0) : 0;
        $maxPercent = (int) config('offers.max_percent_bps', 9000);
        if ($kind === OfferKind::Percent && ($percent < 1 || $percent > $maxPercent)) {
            $errors['percent_bps'] = [__('Choose a percentage between 0.01% and :max%.', ['max' => $maxPercent / 100])];
        }

        $amount = $kind === OfferKind::Fixed ? (int) ($input['amount_minor'] ?? 0) : 0;
        if ($kind === OfferKind::Fixed && $amount < 1) {
            $errors['amount_minor'] = [__('Enter the amount to take off.')];
        }

        $minimum = (int) ($input['min_subtotal_minor'] ?? 0);
        if ($kind === OfferKind::Fixed && $minimum > 0 && $amount > $minimum) {
            $errors['amount_minor'] = [__('The amount off cannot be more than the minimum order.')];
        }

        $buy = $kind === OfferKind::BuyXGetY ? (int) ($input['buy_quantity'] ?? 0) : 0;
        $get = $kind === OfferKind::BuyXGetY ? (int) ($input['get_quantity'] ?? 0) : 0;
        if ($kind === OfferKind::BuyXGetY && ($buy < 1 || $get < 1)) {
            $errors['buy_quantity'] = [__('Say how many to buy and how many are free.')];
        }

        $schedule = $this->schedule((array) ($input['schedule'] ?? []), $errors);

        /*
         * A date and time typed without an offset ("2026-12-20T18:00", from
         * the portal's form) is on the branch's own clock, like happy hours:
         * 18:00 in Lubumbashi is not 18:00 in Kinshasa. A time with an offset
         * keeps it.
         */
        $timezone = (string) (Branch::whereKey($branchId)->value('timezone')
            ?? Branch::where('restaurant_id', $restaurant->getKey())->orderBy('id')->value('timezone')
            ?? 'Africa/Kinshasa');
        // Kept on the application's clock: a model writes a date without its offset.
        $appZone = (string) config('app.timezone', 'UTC');
        $startsAt = isset($input['starts_at']) ? CarbonImmutable::parse((string) $input['starts_at'], $timezone)->setTimezone($appZone) : CarbonImmutable::now();
        $endsAt = isset($input['ends_at']) ? CarbonImmutable::parse((string) $input['ends_at'], $timezone)->setTimezone($appZone) : null;
        if ($endsAt !== null && ! $endsAt->gt($startsAt)) {
            $errors['ends_at'] = [__('The end must be after the start.')];
        }
        if ($endsAt !== null && $endsAt->isPast()) {
            $errors['ends_at'] = [__('The end must be in the future.')];
        }

        if ($errors !== []) {
            throw DomainException::of(ErrorCode::ValidationFailed, $errors);
        }

        return [
            'name' => mb_substr(trim((string) $input['name']), 0, 80),
            'branch_id' => $branchId,
            'kind' => $kind,
            'percent_bps' => $percent,
            'amount_minor' => $amount,
            'max_discount_minor' => $kind === OfferKind::Percent && isset($input['max_discount_minor']) ? (int) $input['max_discount_minor'] : null,
            'buy_quantity' => $buy,
            'get_quantity' => $get,
            'currency' => (string) ($restaurant->getAttribute('currency') ?: 'CDF'),
            'scope' => $scope,
            'target_ids' => $scope === OfferScope::Menu ? null : $targets,
            'min_subtotal_minor' => $minimum,
            'schedule' => $schedule === [] ? null : $schedule,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'max_uses_total' => isset($input['max_uses_total']) ? (int) $input['max_uses_total'] : null,
            'max_uses_per_customer' => isset($input['max_uses_per_customer']) ? (int) $input['max_uses_per_customer'] : null,
        ];
    }

    /**
     * @param  array<int, mixed>  $slots
     * @param  array<string, list<array<mixed>|string>>  $errors  messages from __()
     * @return list<array{days: list<int>, from: string, to: string}>
     */
    private function schedule(array $slots, array &$errors): array
    {
        $clean = [];
        foreach (array_values($slots) as $slot) {
            $days = array_values(array_unique(array_map('intval', (array) ($slot['days'] ?? []))));
            sort($days);
            $from = (string) ($slot['from'] ?? '');
            $to = (string) ($slot['to'] ?? '');

            if ($days === [] || array_filter($days, fn (int $d): bool => $d < 1 || $d > 7) !== []
                || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $from) !== 1 || preg_match('/^([01]\d|2[0-3]):[0-5]\d$|^24:00$/', $to) !== 1
                || $from >= $to) {
                $errors['schedule'] = [__('Each happy hour needs at least one day and a start before its end, on the same day (for example 14:00 to 17:00).')];

                return [];
            }

            $clean[] = ['days' => $days, 'from' => $from, 'to' => $to];
        }

        return $clean;
    }

    /** The saved offer as input, so a partial update keeps the rest. @return array<string, mixed> */
    private function currentInput(Offer $offer): array
    {
        $scope = $offer->getAttribute('scope');
        $targets = (array) ($offer->getAttribute('target_ids') ?? []);
        $publicTargets = $scope === OfferScope::Items
            ? MenuItem::withTrashed()->whereIn('id', $targets)->pluck('public_id')->all()
            : ($scope === OfferScope::Categories ? MenuCategory::withTrashed()->whereIn('id', $targets)->pluck('public_id')->all() : []);
        $branchId = $offer->getAttribute('branch_id');

        return [
            'name' => $offer->getAttribute('name'),
            'kind' => $offer->getAttribute('kind')->value,
            'percent_bps' => $offer->getAttribute('percent_bps'),
            'amount_minor' => $offer->getAttribute('amount_minor'),
            'max_discount_minor' => $offer->getAttribute('max_discount_minor'),
            'buy_quantity' => $offer->getAttribute('buy_quantity'),
            'get_quantity' => $offer->getAttribute('get_quantity'),
            'scope' => $scope?->value,
            'target_ids' => $publicTargets,
            'branch_id' => $branchId === null ? null : Branch::withTrashed()->whereKey($branchId)->value('public_id'),
            'min_subtotal_minor' => $offer->getAttribute('min_subtotal_minor'),
            'schedule' => $offer->getAttribute('schedule') ?? [],
            'starts_at' => $offer->getAttribute('starts_at')?->toIso8601String(),
            'ends_at' => $offer->getAttribute('ends_at')?->toIso8601String(),
            'max_uses_total' => $offer->getAttribute('max_uses_total'),
            'max_uses_per_customer' => $offer->getAttribute('max_uses_per_customer'),
        ];
    }

    /** @return array<string, mixed> */
    private function auditable(Offer $offer): array
    {
        return $offer->only(['name', 'kind', 'percent_bps', 'amount_minor', 'max_discount_minor', 'buy_quantity', 'get_quantity',
            'scope', 'target_ids', 'min_subtotal_minor', 'schedule', 'starts_at', 'ends_at', 'max_uses_total', 'max_uses_per_customer',
            'state', 'review_status', 'branch_id']);
    }
}
