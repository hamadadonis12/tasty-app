<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Application\Earnings\EarningsLedger;
use App\Domain\Deliveries\DeliveryStage;
use App\Events\TipConfirmed;
use App\Models\Delivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A tip added after delivery goes to the driver who delivered the order
 * (tracker #54).
 *
 * Queued and retried: the tip is already on the order when this runs, and
 * the provider's own retry of the webhook is (rightly) ignored as already
 * applied, so a database error here must not lose the driver's money. Safe
 * to run any number of times: the earnings ledger's unique index on
 * (delivery_id, kind) writes the tip once.
 */
final class RecordTipForDriver implements ShouldQueue
{
    use InteractsWithQueue;

    /** Tried for about an hour before it lands in failed_jobs for a person. */
    public int $tries = 8;

    /** @return list<int> seconds between tries */
    public function backoff(): array
    {
        return [10, 30, 60, 120, 300, 600, 1200];
    }

    public function __construct(private readonly EarningsLedger $earnings) {}

    public function handle(TipConfirmed $event): void
    {
        $delivery = Delivery::query()
            ->where('order_id', $event->orderId)
            ->where('stage', DeliveryStage::Delivered->value)
            ->whereNotNull('driver_id')
            ->latest('id')
            ->first();

        if ($delivery !== null) {
            $this->earnings->recordTip($delivery);
        }
    }
}
