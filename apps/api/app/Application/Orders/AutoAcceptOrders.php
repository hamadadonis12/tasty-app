<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Restaurants\BranchSchedule;
use App\Domain\Orders\OrderStatus;
use App\Events\OrderStatusShown;
use App\Jobs\AcceptOrderAutomatically;
use App\Models\Branch;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Orders accepted without anyone pressing Accept (restaurant ops, item 3).
 *
 * Per branch: the owner switches it on, for delivery and/or pickup, and an
 * administrator may force it on or off. An order is only accepted
 * automatically while it is still a new order (placed, its payment
 * confirmed), while the branch is trading for that order's channel and is
 * not paused. Anything else waits for the kitchen as before.
 *
 * It runs on the server, so it works with the portal closed: when the
 * restaurant is told of a new order (the realtime feed's OrderStatusShown
 * for "placed" - on placing it, when its mobile-money payment lands, or
 * when an order for later is released), a queued job tries once; the
 * minute-by-minute restaurants:operations sweep catches anything that job
 * missed. Both go through the state machine on the locked row, so two
 * attempts, or one racing a member of staff, accept the order once.
 */
final class AutoAcceptOrders
{
    /** Why an order was accepted, on its history row. */
    public const REASON = 'auto_accepted';

    public function __construct(
        private readonly OrderStateMachine $orders,
        private readonly BranchSchedule $schedule,
        private readonly KitchenEstimate $estimates,
    ) {}

    /** The realtime feed announced a status: a new order gets a try. */
    public function onOrderStatusShown(OrderStatusShown $event): void
    {
        if ($event->to === OrderStatus::Placed->value) {
            AcceptOrderAutomatically::dispatch($event->orderId)->afterCommit();
        }
    }

    /**
     * Accept the order if the branch's rules allow it now.
     *
     * @return bool whether this call accepted it
     */
    public function attempt(int $orderId, ?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($orderId, $at): bool {
            $order = Order::whereKey($orderId)->lockForUpdate()->first();

            if ($order === null || ! $this->eligible($order, $at)) {
                return false;
            }

            $branch = $order->branch;
            $minutes = (int) ($branch->getAttribute('auto_accept_preparation_minutes') ?? $branch->effectivePreparationMinutes());

            $this->orders->transition(
                $order,
                OrderStatus::Accepted,
                null,
                self::REASON,
                guard: fn (Order $current): bool => $current->status === OrderStatus::Placed && ! $current->isAwaitingPayment(),
            );

            Order::whereKey($orderId)->update(['auto_accepted_at' => now()]);

            // The minutes the branch chose for automatic acceptance give the
            // customer an arrival window at once (close-out).
            $accepted = Order::whereKey($orderId)->first();
            if ($accepted !== null) {
                $this->estimates->record($accepted, $minutes);
            }

            return true;
        });
    }

    /**
     * New orders the first attempt missed (queue down, a deploy), at
     * branches that accept automatically. For the scheduled sweep.
     */
    public function sweep(?CarbonImmutable $at = null): int
    {
        $at ??= CarbonImmutable::now('UTC');
        $accepted = 0;

        $branchIds = Branch::query()
            ->where(fn ($q) => $q->where('auto_accept_override', 'on')
                ->orWhere(fn ($q) => $q->whereNull('auto_accept_override')->where('auto_accept', true)))
            ->pluck('id');

        if ($branchIds->isEmpty()) {
            return 0;
        }

        Order::query()
            ->whereIn('branch_id', $branchIds)
            ->where('status', OrderStatus::Placed->value)
            ->visibleToRestaurant()
            // Not one the queued job is about to handle this very second.
            ->where('updated_at', '<=', $at->subSeconds(20))
            ->orderBy('id')
            ->limit(500)
            ->pluck('id')
            ->each(function ($id) use ($at, &$accepted): void {
                try {
                    if ($this->attempt((int) $id, $at)) {
                        $accepted++;
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return $accepted;
    }

    private function eligible(Order $order, CarbonImmutable $at): bool
    {
        if ($order->status !== OrderStatus::Placed || $order->isAwaitingPayment()) {
            return false;
        }

        $branch = $order->branch;

        if (! $branch instanceof Branch || ! $branch->autoAcceptsOrders() || $branch->status !== 'active') {
            return false;
        }

        if ($branch->restaurant?->status?->isOrderable() !== true) {
            return false;
        }

        $channel = $order->isPickup() ? 'pickup' : 'delivery';

        // Only for the channels chosen, and only while trading for that
        // channel - a pause or closure counts as not trading.
        return in_array($channel, $branch->autoAcceptChannels(), true)
            && $this->schedule->isOpen($branch, $at, $channel);
    }
}
