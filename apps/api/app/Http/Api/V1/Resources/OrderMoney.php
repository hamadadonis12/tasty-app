<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Domain\Disputes\RefundRoute;
use App\Models\Order;
use App\Models\OrderAdjustment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * The money parts of an order that every surface shows the same way:
 * tax (audit G-115), items taken off after placement (audit G-131), money
 * given back on reported problems (QA D8, D10) and who paid a discount
 * (QA R3).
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

    /**
     * Money settled on the order's reported problems (QA D8, D10), oldest
     * first: refunds and points given to the customer and, for the
     * restaurant ($forRestaurant), credits to it as well. Each says how it
     * reaches the customer (RefundRoute) and whether the restaurant pays it
     * - a refund support decides is always taken off the restaurant's next
     * statement; an automatic one only when its rule says so.
     *
     * @return list<array{dispute_id: string, resolution_code: string, amount_centimes: int, currency: string, route: ?string, charged_to_restaurant: ?bool, agreed_at: ?string, expected_by: ?string}>
     */
    public static function refunds(Order $order, bool $forRestaurant = false): array
    {
        $codes = $forRestaurant ? ['refund_customer', 'credit_customer_points', 'credit_restaurant'] : ['refund_customer', 'credit_customer_points'];
        $paidOnline = $order->paymentMethod()->isPrepaid();

        return $order->disputes()
            ->where('status', 'resolved')
            ->whereIn('resolution_code', $codes)
            ->where('resolution_amount_minor', '>', 0)
            ->orderBy('resolved_at')->orderBy('id')
            ->get()
            ->map(function (Model $d) use ($order, $paidOnline): array {
                $code = (string) $d->getAttribute('resolution_code');
                $route = RefundRoute::for($code, $paidOnline);
                $agreed = $d->getAttribute('resolved_at');
                $agreed = $agreed instanceof CarbonInterface ? $agreed : null;
                $decision = (array) ($d->getAttribute('auto_decision') ?? []);

                return [
                    'dispute_id' => (string) $d->getAttribute('public_id'),
                    'resolution_code' => $code,
                    'amount_centimes' => (int) $d->getAttribute('resolution_amount_minor'),
                    'currency' => (string) ($d->getAttribute('currency') ?? $order->currency ?? 'CDF'),
                    // points, mobile_money or support_pays; null for a credit to the restaurant.
                    'route' => $route?->value,
                    'charged_to_restaurant' => match (true) {
                        $code === 'credit_restaurant' => false,
                        $d->getAttribute('auto_resolved_at') === null => true,
                        default => isset($decision['charge_restaurant']) ? (bool) $decision['charge_restaurant'] : null,
                    },
                    'agreed_at' => $agreed?->toIso8601String(),
                    'expected_by' => $route?->expectedBy($agreed)?->toIso8601String(),
                ];
            })->values()->all();
    }

    /**
     * Who paid the order's discount (QA R3): the restaurant's own offer is
     * the restaurant's; a discount code is TastyLife's, the restaurant's or
     * shared, as the code says (its share was kept when the order was
     * placed); points, TastyLife Plus free delivery and a points voucher are
     * always TastyLife's. All parts of discount_centimes.
     *
     * @return array{total_centimes: int, offer_centimes: int, code_centimes: int, points_centimes: int, plus_centimes: int, voucher_centimes: int, restaurant_pays_centimes: int, tastylife_pays_centimes: int}
     */
    public static function discount(Order $order): array
    {
        $total = (int) ($order->discount_centimes ?? 0);
        $offer = min($total, (int) ($order->getAttribute('offer_discount_centimes') ?? 0));
        $code = min($total - $offer, (int) ($order->getAttribute('code_discount_centimes') ?? 0));
        $plus = min($total - $offer - $code, (int) ($order->getAttribute('plus_discount_centimes') ?? 0));
        $voucher = min($total - $offer - $code - $plus, (int) ($order->getAttribute('voucher_discount_centimes') ?? 0));
        $points = max(0, $total - $offer - $code - $plus - $voucher);
        $redemption = $order->getRelationValue('discountRedemption') ?? $order->discountRedemption()->first();
        $codeRestaurant = $redemption instanceof Model && $redemption->getAttribute('status') === 'applied'
            ? min($code, (int) $redemption->getAttribute('restaurant_share_minor'))
            : 0;

        return [
            'total_centimes' => $total,
            'offer_centimes' => $offer,
            'code_centimes' => $code,
            'points_centimes' => $points,
            'plus_centimes' => $plus,
            'voucher_centimes' => $voucher,
            'restaurant_pays_centimes' => $offer + $codeRestaurant,
            'tastylife_pays_centimes' => $total - $offer - $codeRestaurant,
        ];
    }
}
