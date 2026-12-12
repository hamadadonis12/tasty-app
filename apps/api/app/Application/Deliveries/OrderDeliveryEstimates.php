<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\DeliveryEstimates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Answers Ordering's DeliveryEstimates port (plan S4): the drop-off estimate
 * of the order's live delivery - the one that is neither delivered,
 * cancelled nor handed to another driver, as Order::delivery() picks it, so
 * the late rule and the customer's arrival window read the same time.
 */
final class OrderDeliveryEstimates implements DeliveryEstimates
{
    private const OVER = [DeliveryStage::Delivered, DeliveryStage::Cancelled, DeliveryStage::Reassigned];

    public function dropoffEta(int $orderId): ?CarbonImmutable
    {
        $eta = DB::table('deliveries')
            ->where('order_id', $orderId)
            ->whereNotIn('stage', array_map(fn (DeliveryStage $s): string => $s->value, self::OVER))
            ->orderByDesc('id')
            ->value('dropoff_eta_at');

        return $eta === null ? null : CarbonImmutable::parse((string) $eta);
    }
}
