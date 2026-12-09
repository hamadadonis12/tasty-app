<?php

declare(strict_types=1);

namespace App\Application\Promotions;

use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Promotions\PromotionState;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Promotion;
use App\Models\PromotionEvent;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Creating and steering manual Explore promotions.
 *
 * Every change is audited and every state move writes an event, because "who
 * promoted this restaurant, and when" is a question that gets asked after the
 * fact and has to have an answer.
 */
final class PromotionService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EventBus $events,
    ) {}

    public function create(array $attributes, User $actor): Promotion
    {
        return DB::transaction(function () use ($attributes, $actor): Promotion {
            $this->guardRestaurantIsPromotable($attributes['restaurant_id']);

            $promotion = Promotion::create($attributes + [
                'type' => 'manual',
                'state' => PromotionState::Scheduled,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            PromotionEvent::create([
                'promotion_id' => $promotion->id,
                'from_state' => null,
                'to_state' => PromotionState::Scheduled->value,
                'actor_id' => $actor->id,
                'occurred_at' => now(),
            ]);

            $this->audit->record(
                action: 'promotion.created',
                subject: $promotion,
                actor: $actor,
                after: $promotion->only(['placement', 'priority', 'starts_at', 'ends_at']),
            );

            return $promotion;
        });
    }

    public function changeState(Promotion $promotion, PromotionState $to, User $actor, ?string $reason = null): Promotion
    {
        return DB::transaction(function () use ($promotion, $to, $actor, $reason): Promotion {
            $promotion = Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            $from = $promotion->state;

            if ($from === $to) {
                return $promotion;
            }

            if (! $from->canTransitionTo($to)) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'state' => [__('A :from promotion cannot become :to.', [
                        'from' => mb_strtolower($from->label()),
                        'to' => mb_strtolower($to->label()),
                    ])],
                    'allowed' => array_map(fn (PromotionState $s): string => $s->value, $from->allowedNext()),
                ]);
            }

            if ($to === PromotionState::Active) {
                $this->guardRestaurantIsPromotable($promotion->restaurant_id);
            }

            $promotion->forceFill(['state' => $to, 'updated_by' => $actor->id])->save();

            PromotionEvent::create([
                'promotion_id' => $promotion->id,
                'from_state' => $from->value,
                'to_state' => $to->value,
                'actor_id' => $actor->id,
                'reason' => $reason,
                'occurred_at' => now(),
            ]);

            $this->audit->record(
                action: 'promotion.state_changed',
                subject: $promotion,
                actor: $actor,
                reason: $reason,
                before: ['state' => $from->value],
                after: ['state' => $to->value],
            );

            $this->events->promotionStateChanged($promotion->restaurant_id, $promotion->public_id, $to->value);

            return $promotion->fresh();
        });
    }

    public function update(Promotion $promotion, array $attributes, User $actor): Promotion
    {
        return DB::transaction(function () use ($promotion, $attributes, $actor): Promotion {
            /*
             * Locked, and checked against what is saved now (audit G-158):
             * two administrators editing at once could each pass the checks
             * on a stale copy. A stopped or expired promotion is finished and
             * is not edited back to life; the end must stay after the start.
             */
            $promotion = Promotion::whereKey($promotion->getKey())->lockForUpdate()->firstOrFail();

            $state = $promotion->getAttribute('state');
            $state = $state instanceof PromotionState ? $state : PromotionState::from((string) $state);
            if (in_array($state, [PromotionState::Stopped, PromotionState::Expired], true)) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'state' => [__('This promotion has ended and can no longer be changed. Create a new one.')],
                ]);
            }

            $startsAt = Carbon::parse($attributes['starts_at'] ?? $promotion->getAttribute('starts_at'));
            $end = array_key_exists('ends_at', $attributes) ? $attributes['ends_at'] : $promotion->getAttribute('ends_at');
            $endsAt = $end === null ? null : Carbon::parse($end);

            if ($endsAt !== null && ! $endsAt->gt($startsAt)) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'ends_at' => [__('The end must be after the start.')],
                ]);
            }

            $before = $promotion->only(['placement', 'priority', 'starts_at', 'ends_at']);

            $promotion->forceFill($attributes + ['updated_by' => $actor->id])->save();

            $this->audit->record(
                action: 'promotion.updated',
                subject: $promotion,
                actor: $actor,
                before: $before,
                after: $promotion->only(['placement', 'priority', 'starts_at', 'ends_at']),
            );

            return $promotion->fresh();
        });
    }

    /**
     * Move promotions across their scheduled boundaries.
     *
     * Runs on a schedule rather than being computed on read, so the state an
     * administrator sees in the portal is the state the ordering uses. The
     * ordering also re-checks the window, so a delayed run cannot promote an
     * expired restaurant - this keeps the display honest, it is not the
     * safety mechanism.
     *
     * @return array{activated: int, expired: int}
     */
    public function reconcileSchedules(): array
    {
        /*
         * One row at a time, each audited (audit G-156): a promotion that
         * started or ended on its own used to leave no trace of when or why.
         */
        $activated = 0;
        $toStart = Promotion::query()
            ->where('state', PromotionState::Scheduled)
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->whereHas('restaurant', fn ($q) => $q->where('status', RestaurantStatus::Active))
            ->get();

        foreach ($toStart as $promotion) {
            $promotion->forceFill(['state' => PromotionState::Active])->save();
            $this->audit->record('promotion.started_on_schedule', subject: $promotion,
                before: ['state' => PromotionState::Scheduled->value], after: ['state' => PromotionState::Active->value],
                reason: 'promotion_start_reached');
            $activated++;
        }

        $expired = 0;
        $toEnd = Promotion::query()
            ->whereIn('state', [PromotionState::Scheduled, PromotionState::Active, PromotionState::Paused])
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->get();

        foreach ($toEnd as $promotion) {
            $before = $promotion->getAttribute('state');
            $promotion->forceFill(['state' => PromotionState::Expired])->save();
            $this->audit->record('promotion.ended_on_schedule', subject: $promotion,
                before: ['state' => $before instanceof \BackedEnum ? $before->value : (string) $before],
                after: ['state' => PromotionState::Expired->value],
                reason: 'promotion_end_reached');
            $expired++;
        }

        return ['activated' => $activated, 'expired' => $expired];
    }

    /**
     * A suspended, pending or closed restaurant cannot be promoted.
     *
     * Checked when a promotion is created and again when one is activated,
     * because the restaurant's status can change in between.
     */
    private function guardRestaurantIsPromotable(int $restaurantId): void
    {
        $restaurant = Restaurant::findOrFail($restaurantId);

        if (! $restaurant->status->isOrderable()) {
            throw DomainException::of(ErrorCode::RestaurantSuspended, [
                'status' => $restaurant->status->value,
            ]);
        }
    }
}
