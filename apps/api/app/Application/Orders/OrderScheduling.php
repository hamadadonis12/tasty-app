<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Cities\CityDirectory;
use App\Application\Restaurants\BranchSchedule;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\RouteEstimator;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Orders for later (tracker G-124).
 *
 * The customer chooses a slot instead of "as soon as possible". A slot T is
 * offered, and accepted, only when the kitchen can make it in time inside
 * its opening hours: the order is released to the restaurant at
 *
 *     R = T - preparation time - travel estimate (with the dispatch buffer)
 *
 * and R must fall inside an open window with the food ready (R + preparation)
 * before that window closes. That is the same rule an order placed now
 * meets - the branch is open when the kitchen gets it - moved to later.
 * Closures and split services come from BranchSchedule, busy mode from the
 * branch's effective preparation time.
 *
 * Checked when the order is placed and again when it is released: a closure
 * added since, a restaurant suspended since, or a scheduler that ran far too
 * late cancels the order with its own reason rather than sending a kitchen
 * an order it cannot cook. Busy mode at release makes the release earlier,
 * not a refusal: the preparation time is read again every minute.
 */
final class OrderScheduling
{
    /** The channel name for collecting an order yourself (CartValidator::PICKUP). */
    private const PICKUP = 'pickup';

    /** How far ahead of its slot an order can be released at the most. */
    private const RELEASE_LOOKAHEAD_HOURS = 12;

    public function __construct(
        private readonly BranchSchedule $schedule,
        private readonly RouteEstimator $routes,
        private readonly OrderStateMachine $orders,
        private readonly CityDirectory $cities,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('orders.scheduling.enabled', true);
    }

    /**
     * Orders one branch takes for the same slot (0: no limit). Forty
     * customers booking 12:30 would otherwise all reach one kitchen in the
     * same minute.
     */
    public static function capacity(): int
    {
        return max(0, (int) config('orders.scheduling.max_per_slot', 5));
    }

    public static function slotMinutes(): int
    {
        return max(5, (int) config('orders.scheduling.slot_minutes', 15));
    }

    /**
     * Minutes from the kitchen getting the order to the food arriving,
     * without the preparation time: travel plus the dispatch buffer for a
     * delivery, nothing for a pickup.
     */
    public function travelMinutes(Branch $branch, ?string $dropoffCell, bool $pickup): int
    {
        if ($pickup) {
            return 0;
        }

        $buffer = max(0, (int) config('orders.scheduling.dispatch_buffer_minutes', 10));

        if ($dropoffCell === null || (string) $branch->getAttribute('h3_cell') === '') {
            return $buffer;
        }

        try {
            $minutes = (int) ceil((float) $this->routes->estimate((string) $branch->getAttribute('h3_cell'), $dropoffCell)['minutes']);
        } catch (Throwable) {
            // No estimate: plan with the buffer alone rather than refuse.
            $minutes = 0;
        }

        return max(0, $minutes) + $buffer;
    }

    /**
     * The slots a customer may choose, earliest first.
     *
     * @return list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    public function slots(Branch $branch, int $travelMinutes, ?CarbonImmutable $now = null, ?string $channel = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $prep = $branch->effectivePreparationMinutes();
        $lead = $prep + $travelMinutes;
        $step = self::slotMinutes();
        $horizon = $this->horizon($branch, $now);
        $slots = [];

        // The hours of the order's channel (restaurant ops, item 1).
        foreach ($this->schedule->openWindows($branch, $now, $horizon, $channel) as [$open, $close]) {
            // T such that the kitchen gets it inside the window and the food
            // is ready before the window closes.
            $first = $this->onGrid($branch, $open->addMinutes($lead)->max($now->addMinutes($lead)));
            $last = $close->addMinutes($lead - $prep);
            // A pick-up slot is a time to come to the counter: the whole slot
            // ends by closing time, so nobody is sent to collect food as the
            // restaurant shuts (staging QA R9: slots ran up to 23:00, the
            // closing time itself). Preparation is already in $first.
            if ($channel === self::PICKUP) {
                $last = $last->min($close->subMinutes($step));
            }

            for ($t = $first; $t->lte($last) && $t->lte($horizon); $t = $t->addMinutes($step)) {
                $slots[$t->getTimestamp()] = ['starts_at' => $t, 'ends_at' => $t->addMinutes($step)];
            }
        }

        ksort($slots);

        // Full slots are not offered (A2).
        $taken = $this->taken($branch, $now, $horizon);
        $capacity = self::capacity();
        if ($capacity > 0) {
            $slots = array_filter($slots, fn (array $slot): bool => ($taken[$slot['starts_at']->getTimestamp()] ?? 0) < $capacity);
        }

        return array_values($slots);
    }

    /**
     * Refuse a slot that cannot be met. Returns the slot as an instant.
     */
    public function assertBookable(Branch $branch, CarbonImmutable $slot, int $travelMinutes, ?CarbonImmutable $now = null, bool $lockSlot = false, ?string $channel = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now('UTC');
        $slot = $slot->utc();

        if (! self::enabled()) {
            throw $this->refusal('scheduling_off', __('Ordering for later is not available right now.'));
        }

        if (! $this->onGrid($branch, $slot)->equalTo($slot)) {
            throw $this->refusal('not_a_slot', __('Choose one of the times offered.'));
        }

        $prep = $branch->effectivePreparationMinutes();
        $release = $slot->subMinutes($prep + $travelMinutes);

        if ($release->lt($now)) {
            throw $this->refusal('too_soon', __('That time is too soon for the restaurant to prepare your order. Choose a later time.'));
        }

        if ($slot->gt($this->horizon($branch, $now))) {
            throw $this->refusal('too_far', __('That time is too far ahead. Choose a time in the next :days days.', ['days' => $this->maxDays()]));
        }

        // Pick-up: the slot must also end by closing time (R9).
        $openUntil = $channel === self::PICKUP ? $slot->addMinutes(self::slotMinutes()) : null;
        if (! $this->kitchenCanMake($branch, $release, $prep, $channel, $openUntil)) {
            throw $this->refusal('branch_closed', __('The restaurant is closed at that time. Choose another time.'));
        }

        $this->assertRoom($branch, $slot, $lockSlot);

        return $slot;
    }

    /**
     * Refuse a slot the branch already has its fill of.
     *
     * At placement ($lock) the count is taken under a transaction-scoped
     * advisory lock on this branch and slot, so two customers booking the
     * last place at once cannot both get it; the lock is released with the
     * placement's transaction. Cancelled orders free their place.
     */
    public function assertRoom(Branch $branch, CarbonImmutable $slot, bool $lock = false): void
    {
        $capacity = self::capacity();

        if ($capacity === 0) {
            return;
        }

        if ($lock) {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['order-slot:'.$branch->getKey().':'.$slot->getTimestamp()]);
        }

        $booked = Order::query()
            ->where('branch_id', $branch->getKey())
            ->where('scheduled_for', $slot->utc())
            ->where('status', '<>', OrderStatus::Cancelled->value)
            ->count();

        if ($booked >= $capacity) {
            throw $this->refusal('full', __('That time is fully booked. Choose another time.'));
        }
    }

    /**
     * Orders already booked per slot start (unix time) in a window.
     *
     * @return array<int, int>
     */
    private function taken(Branch $branch, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return Order::query()
            ->where('branch_id', $branch->getKey())
            ->whereBetween('scheduled_for', [$from, $to])
            ->where('status', '<>', OrderStatus::Cancelled->value)
            ->selectRaw('scheduled_for, count(*) as booked')
            ->groupBy('scheduled_for')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row): array => [CarbonImmutable::parse((string) $row->scheduled_for)->getTimestamp() => (int) $row->booked])
            ->all();
    }

    /** When the restaurant should get this scheduled order, as things stand now. */
    public function releaseAt(Order $order, ?Branch $branch = null): ?CarbonImmutable
    {
        $for = $order->getAttribute('scheduled_for');

        if ($for === null) {
            return null;
        }

        $branch ??= $order->getRelationValue('branch');
        $prep = $branch instanceof Branch ? $branch->effectivePreparationMinutes() : 0;

        return CarbonImmutable::instance($for)->subMinutes($prep + (int) $order->getAttribute('scheduled_travel_minutes'));
    }

    /**
     * Release every scheduled order whose time has come.
     *
     * Each order in its own transaction, so one that fails cannot hold the
     * others back. An order still waiting for its mobile-money payment is
     * left alone: orders:expire-unpaid cancels it if the money never comes.
     *
     * @return array{released: int, cancelled: int}
     */
    public function releaseDue(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $released = 0;
        $cancelled = 0;

        Order::query()
            ->where('status', OrderStatus::Scheduled->value)
            ->where('scheduled_for', '<=', $now->addHours(self::RELEASE_LOOKAHEAD_HOURS))
            ->with('branch.restaurant')
            // By id, not by page: released rows leave the filter as they go,
            // and offset paging would skip every other page.
            ->lazyById(500)
            ->each(function (Order $order) use ($now, &$released, &$cancelled): void {
                try {
                    match ($this->releaseOne($order, $now)) {
                        'released' => $released++,
                        'cancelled' => $cancelled++,
                        default => null,
                    };
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return ['released' => $released, 'cancelled' => $cancelled];
    }

    /** @return 'released'|'cancelled'|'waiting' */
    private function releaseOne(Order $order, CarbonImmutable $now): string
    {
        $branch = $order->getRelationValue('branch');

        if (! $branch instanceof Branch || $order->isAwaitingPayment()) {
            return 'waiting';
        }

        $releaseAt = $this->releaseAt($order, $branch);

        if ($releaseAt === null || $releaseAt->gt($now)) {
            return 'waiting';
        }

        $slot = CarbonImmutable::instance($order->getAttribute('scheduled_for'));
        $deadline = $slot->addMinutes(max(1, (int) config('orders.scheduling.late_release_cancel_minutes', 60)));
        $active = $branch->getAttribute('status') === 'active'
            && $branch->getRelationValue('restaurant')?->getAttribute('status')?->isOrderable() === true;
        $channel = (string) ($order->getAttribute('fulfilment') ?: 'delivery');
        $open = $active && $this->schedule->isOpen($branch, $now, $channel);

        /*
         * Closed right now. Busy mode can move the release before opening
         * time: then the order waits for the opening, as long as the food
         * can still arrive in time. A closure that runs past that, or a
         * restaurant no longer trading, cancels it now - the customer hears
         * at once rather than at the slot.
         */
        if (! $open && $active && $now->lte($deadline)) {
            $next = $this->schedule->nextOpeningAt($branch, $now, $channel);

            if ($next !== null && $next->addMinutes($branch->effectivePreparationMinutes())->lte($deadline)) {
                return 'waiting';
            }
        }

        $late = $now->gt($deadline);
        $trading = $open;

        return DB::transaction(function () use ($order, $late, $trading): string {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->status !== OrderStatus::Scheduled) {
                return 'waiting';
            }

            if ($late || ! $trading) {
                $this->orders->transition(
                    $locked,
                    OrderStatus::Cancelled,
                    null,
                    $late ? 'scheduled_release_too_late' : 'scheduled_release_branch_closed',
                    CancellationReason::ScheduleMissed,
                );

                return 'cancelled';
            }

            // To the kitchen as a new order; the state machine stamps
            // released_at, from which the time to accept is counted.
            $this->orders->transition($locked, OrderStatus::Placed, null, 'scheduled_release');

            return 'released';
        });
    }

    private function kitchenCanMake(Branch $branch, CarbonImmutable $release, int $prep, ?string $channel = null, ?CarbonImmutable $openUntil = null): bool
    {
        // Open from the order reaching the kitchen until the food is ready,
        // or, for a pick-up, until the end of the slot the customer comes in.
        $until = $release->addMinutes($prep)->max($openUntil ?? $release);
        foreach ($this->schedule->openWindows($branch, $release, $until->addSecond(), $channel) as [$open, $close]) {
            if ($open->lte($release) && $close->gte($until)) {
                return true;
            }
        }

        // A zero-length preparation inside a window.
        return $prep === 0 && $openUntil === null && $this->schedule->isOpen($branch, $release, $channel);
    }

    /** The first slot boundary at or after $at, in the branch's local time. */
    private function onGrid(Branch $branch, CarbonImmutable $at): CarbonImmutable
    {
        $step = self::slotMinutes();
        $local = $at->setTimezone($this->timezone($branch));
        $midnight = $local->startOfDay();
        $minutes = (int) ceil(($local->getTimestamp() - $midnight->getTimestamp()) / 60);
        $rounded = (int) (ceil($minutes / $step) * $step);

        return $midnight->addMinutes($rounded)->utc();
    }

    /** The end of the last day a customer may order for, in local time. */
    private function horizon(Branch $branch, CarbonImmutable $now): CarbonImmutable
    {
        return $now->setTimezone($this->timezone($branch))->startOfDay()->addDays($this->maxDays() + 1)->utc();
    }

    private function maxDays(): int
    {
        return max(0, (int) config('orders.scheduling.max_days_ahead', 3));
    }

    private function timezone(Branch $branch): string
    {
        return (string) ($branch->getAttribute('timezone') ?: $this->cities->timezone((int) $branch->getAttribute('city_id')));
    }

    private function refusal(string $reason, string $message): DomainException
    {
        return DomainException::of(ErrorCode::SlotUnavailable, ['reason' => $reason], $message);
    }
}
