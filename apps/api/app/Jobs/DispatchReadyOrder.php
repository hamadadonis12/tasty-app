<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Dispatch\DispatchService;
use App\Application\Risk\RiskRules;
use App\Domain\Orders\OrderStatus;
use App\Models\Delivery;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Find a driver for a ready order, and keep trying while there is none.
 *
 * Dispatch that finds nobody - no driver online with a fresh position - is a
 * correct answer, not a failure, so it is not retried as one. The job puts
 * itself back on the queue and asks again in thirty seconds, for ten minutes;
 * after that the scheduled sweep keeps asking every minute. Before this, an
 * order dispatched while nobody was online had a delivery with no offers and
 * nothing would ever look at it again.
 */
final class DispatchReadyOrder implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Thirty-second retries for ten minutes; the sweep takes over after. */
    public int $tries = 21;

    /** Two jobs for one order would race to create two deliveries. */
    public int $uniqueFor = 600;

    public function __construct(public readonly int $orderId) {}

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    public function handle(DispatchService $dispatch): void
    {
        $order = Order::with('delivery')->find($this->orderId);

        // Cancelled, or already on its way: nothing left to do.
        if ($order === null || $order->status !== OrderStatus::Ready) {
            return;
        }

        // The customer collects a pickup order; no driver is sent (G-131).
        if ($order->isPickup()) {
            return;
        }

        // Waiting for an administrator to look at a risk flag (G-118). The
        // release puts it back on this queue.
        if (! app(RiskRules::class)->mayDispatch($order)) {
            return;
        }

        /** @var Delivery|null $delivery */
        $delivery = $order->delivery;

        if ($delivery === null) {
            $delivery = $dispatch->dispatch($order);
        } elseif (self::isStarved($delivery)) {
            $dispatch->redispatch($delivery);
        } else {
            return;
        }

        $current = Delivery::query()->find($delivery->id);

        if ($current !== null && self::isStarved($current)) {
            Log::info('No driver available for a ready order; trying again shortly.', [
                'order_id' => $order->id,
                'attempt' => $this->attempts(),
            ]);

            /*
             * The last try ends normally (audit NF-046). Releasing it again
             * marked the job failed, so every order that waited over ten
             * minutes added a failed job and set off the failed-jobs alert.
             * The scheduled sweep keeps looking after this.
             */
            if ($this->attempts() < $this->tries) {
                $this->release(30);
            }
        }
    }

    /**
     * A delivery waiting for a driver with nobody being asked.
     *
     * Not the same as "offered and waiting for an answer" - that one has an
     * open offer and the sweep handles it when the offer lapses.
     */
    public static function isStarved(Delivery $delivery): bool
    {
        return $delivery->driver_id === null
            && ! $delivery->stage->isTerminal()
            && ! $delivery->offers()->where('status', 'offered')->where('expires_at', '>', now())->exists();
    }
}
