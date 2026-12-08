<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Application\Earnings\EarningsLedger;
use App\Domain\Deliveries\DeliveryStage;
use App\Events\TipConfirmed;
use App\Models\Delivery;

/**
 * A tip added after delivery goes to the driver who delivered the order
 * (tracker #54). Written once: the earnings ledger's unique index on
 * (delivery_id, kind) makes a repeated event harmless.
 */
final class RecordTipForDriver
{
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
