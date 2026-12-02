<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Closes offers whose deadline has passed, and re-dispatches their deliveries.
 *
 * Without this an offer sits at status 'offered' forever once its deadline
 * lapses. Two things follow, and both were observed on a running system: the
 * driver who let it lapse is skipped for that delivery permanently, because
 * dispatch will not re-offer to someone who already holds an open offer; and
 * the order quietly stops being dispatched to anyone, because the delivery
 * still looks like it has an offer outstanding.
 *
 * The expiry itself is already enforced - an expired offer cannot be accepted -
 * so this is about not stranding the order, not about security.
 */
final class OfferSweeper
{
    public function __construct(
        private readonly DispatchService $dispatch,
        private readonly EventBus $events,
    ) {}

    /**
     * @return array{expired: int, redispatched: int}
     */
    public function sweep(): array
    {
        $lapsed = DispatchOffer::query()
            ->where('status', 'offered')
            ->where('expires_at', '<=', now())
            ->with(['delivery.order.branch', 'driver'])
            ->get();

        $redispatched = $this->retryStarved();

        if ($lapsed->isEmpty()) {
            return ['expired' => 0, 'redispatched' => $redispatched];
        }

        foreach ($lapsed as $offer) {
            DB::transaction(function () use ($offer): void {
                // Conditional, so an acceptance that landed in the same moment
                // wins rather than being overwritten by the sweeper.
                DispatchOffer::whereKey($offer->id)
                    ->where('status', 'offered')
                    ->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);

                // The driver is available again immediately, rather than after
                // whatever timeout they imagined they were serving.
                $offer->driver?->forceFill(['idle_since' => now()])->save();
            });

            $delivery = Delivery::query()->with('order')->find($offer->delivery_id);

            if ($delivery === null) {
                continue;
            }

            // Only if nobody has taken it in the meantime, and only while the
            // customer still wants the order (audit N-04).
            if ($delivery->driver_id !== null || self::stageOf($delivery)->isTerminal() || ! self::orderStillWanted($delivery)) {
                continue;
            }

            if ($this->safely(fn () => $this->dispatch->redispatch($delivery), $delivery) !== null) {
                $redispatched++;
            }
        }

        return ['expired' => $lapsed->count(), 'redispatched' => $redispatched];
    }

    /**
     * Deliveries waiting for a driver with nobody being asked.
     *
     * Dispatch that finds no driver creates the delivery anyway, with no
     * offer - and this sweep only used to look at offers that lapsed, so such
     * a delivery was never looked at again. The order sat ready, invisible to
     * the admin queue because it had a delivery, until somebody noticed a
     * customer complaining. Now it is asked about every minute, and offered
     * to the first driver who comes online.
     *
     * Thirty seconds' grace, so this does not race the job that is already
     * retrying a delivery it has just created.
     */
    private function retryStarved(): int
    {
        $starved = Delivery::query()
            ->whereNull('driver_id')
            ->whereNotIn('stage', [
                DeliveryStage::Delivered->value,
                DeliveryStage::Cancelled->value,
                DeliveryStage::Reassigned->value,
            ])
            ->where('created_at', '<', now()->subSeconds(30))
            // A cancelled or finished order must never be offered again:
            // a driver could accept it, hand it over and be paid (audit N-04).
            ->whereHas('order', fn ($q) => $q->whereNotIn('status', [
                OrderStatus::Cancelled->value,
                OrderStatus::Delivered->value,
            ]))
            ->whereDoesntHave('offers', fn ($q) => $q->where('status', 'offered')->where('expires_at', '>', now()))
            ->with('order.branch')
            ->get();

        $count = 0;

        foreach ($starved as $delivery) {
            if ($this->safely(fn () => $this->dispatch->redispatch($delivery), $delivery) !== null) {
                $count++;
            }
        }

        return $count;
    }

    private static function stageOf(Delivery $delivery): DeliveryStage
    {
        /** @var DeliveryStage $stage */
        $stage = $delivery->stage;

        return $stage;
    }

    private static function orderStillWanted(Delivery $delivery): bool
    {
        $order = $delivery->order;

        return $order instanceof Order && ! $order->status->isTerminal();
    }

    /**
     * One broken delivery must not stop the sweep for every other order.
     */
    private function safely(callable $work, Delivery $delivery): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            Log::error('Offer sweep: re-dispatch failed for one delivery.', [
                'delivery_id' => $delivery->id,
                'error' => $e->getMessage(),
            ]);
            report($e);

            return null;
        }
    }
}
