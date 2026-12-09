<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Orders\OrderStateMachine;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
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
            ->with(['driver', 'delivery'])
            ->get();

        $expired = 0;
        $touched = [];

        /*
         * Lapsed offers are closed first, then every delivery left without a
         * live offer is retried once (audit NF-032).
         *
         * The old order - retry starved deliveries, then close lapsed offers
         * and re-offer each of those too - offered a delivery whose offer had
         * just lapsed twice in the same run, to the second and third best
         * drivers, even with one driver at a time configured.
         */
        foreach ($lapsed as $offer) {
            $closed = DB::transaction(function () use ($offer): bool {
                // Conditional, so an acceptance that landed in the same moment
                // wins rather than being overwritten by the sweeper.
                $updated = DispatchOffer::whereKey($offer->id)
                    ->where('status', 'offered')
                    ->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);

                // The driver is available again immediately - but only if
                // this sweep is what closed the offer; an acceptance that won
                // the race must not have its driver's waiting time reset
                // (audit G-152).
                if ($updated > 0) {
                    // Their waiting time is kept, not restarted (G-175).
                    $missedBy = $offer->getRelationValue('driver');
                    if ($missedBy instanceof Driver && $missedBy->getAttribute('idle_since') === null) {
                        $missedBy->forceFill(['idle_since' => now()])->save();
                    }

                    $driver = $offer->getRelationValue('driver');
                    $delivery = $offer->getRelationValue('delivery');
                    if ($driver instanceof Driver && $delivery instanceof Delivery) {
                        $this->events->offerExpired($driver, $delivery);
                    }
                }

                return $updated > 0;
            });

            if ($closed) {
                $expired++;
                $touched[$offer->delivery_id] = true;
            }
        }

        $redispatched = $this->retryStarved(array_keys($touched));

        $this->cancelLongStarved();

        return ['expired' => $expired, 'redispatched' => $redispatched];
    }

    /**
     * An order nobody would take is not left waiting for ever (audit G-134).
     *
     * Once every nearby driver has declined, the order used to be asked
     * about every minute indefinitely, with no message to the customer.
     * After the configured wait (`dispatch.starved_cancel_after_minutes`,
     * 0 = never) it is cancelled with a reason the customer is shown, which
     * also gives back their points and stock. Only orders still at the
     * restaurant: food a driver is carrying is never cancelled here.
     */
    private function cancelLongStarved(): void
    {
        $minutes = (int) config('dispatch.starved_cancel_after_minutes');

        if ($minutes <= 0) {
            return;
        }

        $stuck = Delivery::query()
            ->whereNull('driver_id')
            ->where('stage', DeliveryStage::OfferPending->value)
            ->where('created_at', '<', now()->subMinutes($minutes))
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Ready->value))
            ->whereDoesntHave('offers', fn ($q) => $q->where('status', 'offered')->where('expires_at', '>', now()))
            ->with('order')
            ->get();

        foreach ($stuck as $delivery) {
            $this->safely(function () use ($delivery): void {
                $order = Order::query()->find($delivery->order_id);

                if ($order === null || ! $order->status->canTransitionTo(OrderStatus::Cancelled)) {
                    return;
                }

                Log::warning('No driver accepted a ready order; cancelling it.', [
                    'order_id' => $order->id,
                    'delivery_id' => $delivery->id,
                ]);

                try {
                    app(OrderStateMachine::class)->transition(
                        $order,
                        OrderStatus::Cancelled,
                        // A code, worded when shown (audit NF-054).
                        reason: 'no_driver_accepted',
                        code: CancellationReason::NoDriver,
                        /*
                         * Checked again once the delivery and the order are
                         * locked (review F3): a driver who accepted after the
                         * select keeps the job. The transition locks the
                         * delivery before calling this, so the read below
                         * sees the accept that committed.
                         */
                        guard: fn (Order $current): bool => $current->status === OrderStatus::Ready
                            && Delivery::query()->whereKey($delivery->id)
                                ->whereNull('driver_id')
                                ->where('stage', DeliveryStage::OfferPending->value)
                                ->exists(),
                    );
                } catch (DomainException $e) {
                    // A driver took it in the meantime: nothing to cancel.
                    if ($e->errorCode !== ErrorCode::InvalidStageTransition) {
                        throw $e;
                    }
                }
            }, $delivery);
        }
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
    /**
     * @param  array<int, int>  $justLapsed  deliveries whose offer this sweep
     *                                       just closed: retried at once,
     *                                       without the grace period
     */
    private function retryStarved(array $justLapsed = []): int
    {
        $starved = Delivery::query()
            ->whereNull('driver_id')
            ->whereNotIn('stage', [
                DeliveryStage::Delivered->value,
                DeliveryStage::Cancelled->value,
                DeliveryStage::Reassigned->value,
            ])
            ->where(fn ($q) => $q->where('created_at', '<', now()->subSeconds(30))
                ->when($justLapsed !== [], fn ($q) => $q->orWhereIn('id', $justLapsed)))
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
