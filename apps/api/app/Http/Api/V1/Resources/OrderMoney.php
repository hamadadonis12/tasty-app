<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Models\Order;
use App\Models\OrderAdjustment;

/**
 * The money parts of an order that every surface shows the same way:
 * tax (audit G-115) and items taken off after placement (audit G-131).
 */
final class OrderMoney
{
    /**
     * @return array{tax_centimes: int, rate_basis_points: ?int, inclusive: bool, label: ?string}
     */
    public static function tax(Order $order): array
    {
        return [
            'tax_centimes' => (int) ($order->getAttribute('tax_centimes') ?? 0),
            'rate_basis_points' => $order->getAttribute('tax_rate_basis_points') === null ? null : (int) $order->getAttribute('tax_rate_basis_points'),
            // Already in the prices (shown, not added), or added on top.
            'inclusive' => (bool) $order->getAttribute('tax_inclusive'),
            'label' => $order->getAttribute('tax_label'),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function adjustments(Order $order): array
    {
        return OrderAdjustment::query()->where('order_id', $order->getKey())->orderBy('id')->get()->map(fn (OrderAdjustment $a): array => [
            'id' => $a->public_id,
            'item' => $a->item_name,
            'quantity' => $a->quantity,
            'reason' => $a->reason,
            'amount_centimes' => $a->amount_centimes,
            'tax_centimes' => $a->tax_centimes,
            // Record only: 'due' means the customer paid online and is owed
            // this back; 'none' means they pay that much less in cash.
            'refund_status' => $a->refund_status,
            'refund_centimes' => $a->refund_centimes,
            'created_at' => $a->created_at?->toIso8601String(),
        ])->values()->all();
    }
}
