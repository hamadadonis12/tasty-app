<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Realtime\EventBus;
use App\Models\DispatchOffer;
use Illuminate\Support\Facades\DB;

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

        if ($lapsed->isEmpty()) {
            return ['expired' => 0, 'redispatched' => 0];
        }

        $redispatched = 0;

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

            $delivery = $offer->delivery->fresh();

            // Only if nobody has taken it in the meantime.
            if ($delivery->driver_id !== null || $delivery->stage->isTerminal()) {
                continue;
            }

            if ($this->dispatch->redispatch($delivery) !== null) {
                $redispatched++;
            }
        }

        return ['expired' => $lapsed->count(), 'redispatched' => $redispatched];
    }
}
