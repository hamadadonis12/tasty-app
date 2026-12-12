<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Domain\Orders\OrderStatus;
use App\Models\City;
use App\Models\Order;
use App\Models\SettlementAdjustment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The restaurant's part of a voucher it funded (close-out: vouchers).
 *
 * A discount code can be paid for by TastyLife (the default), by the
 * restaurant, or shared. The restaurant's part was worked out and kept on the
 * redemption when the order was placed. Once the order is delivered, it is
 * taken off the restaurant's next statement as an adjustment with the reason
 * "voucher_funding" - the same way every other correction reaches a
 * statement, so it shows as its own line with the order reference.
 *
 * Safe to run again: an order gets at most one such adjustment. A cancelled
 * order never gets one (its code was released). The adjustment is dated when
 * the order was delivered, so it belongs to the period it happened in.
 */
final class VoucherFunding
{
    public const REASON = 'voucher_funding';

    /** @return int how many adjustments were made */
    public function chargeDue(City $city, CarbonImmutable $end): int
    {
        $orders = Order::query()
            ->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->join('restaurants', 'restaurants.id', '=', 'branches.restaurant_id')
            ->where('restaurants.city_id', $city->getKey())
            ->where('orders.status', OrderStatus::Delivered->value)
            ->where('orders.delivered_at', '<', $end)
            ->whereHas('discountRedemption', fn ($q) => $q->where('status', 'applied')->where('restaurant_share_minor', '>', 0))
            ->whereNotExists(fn ($q) => $q->from('settlement_adjustments')
                ->whereColumn('settlement_adjustments.order_id', 'orders.id')
                ->where('settlement_adjustments.reason_code', self::REASON))
            ->select('orders.*', 'branches.restaurant_id as settle_restaurant_id')
            ->with('discountRedemption.discountCode:id,code')
            ->orderBy('orders.id')
            ->get();

        return DB::transaction(function () use ($orders): int {
            foreach ($orders as $order) {
                $redemption = $order->getRelationValue('discountRedemption');
                $share = (int) $redemption?->getAttribute('restaurant_share_minor');

                SettlementAdjustment::create([
                    'party_type' => 'restaurant',
                    'restaurant_id' => (int) $order->getAttribute('settle_restaurant_id'),
                    'currency' => (string) $redemption?->getAttribute('currency'),
                    'amount_minor' => -$share,
                    'reason_code' => self::REASON,
                    'order_id' => $order->getKey(),
                    'note' => sprintf('Discount code %s on %s, paid by the restaurant', (string) $redemption?->getRelationValue('discountCode')?->getAttribute('code'), (string) $order->getAttribute('reference')),
                    'created_at' => $order->getAttribute('delivered_at'),
                    'updated_at' => now(),
                ]);
            }

            return $orders->count();
        });
    }
}
