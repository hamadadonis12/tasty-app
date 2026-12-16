<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Customers\CartValidator;
use App\Application\Growth\PlusBenefits;
use App\Application\Growth\RewardVouchers;
use App\Models\Branch;
use App\Models\City;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\RewardVoucher;

/**
 * The delivery fees TastyLife waives at checkout (TastyLife Plus package):
 * a Plus member's free delivery, then a free-delivery voucher bought with
 * points for what is left of the delivery fee.
 *
 * Worked out after the restaurant's own offer (a free-delivery offer leaves
 * nothing to waive), and the same way for the checkout total and for
 * placement, so the two agree. TastyLife pays for both: the order keeps its
 * fees, the restaurant's statement is unchanged, and the waivers are
 * discounts of their own (orders.plus_discount_centimes,
 * orders.voucher_discount_centimes).
 */
final class DeliveryWaivers
{
    public function __construct(
        private readonly PlusBenefits $plus,
        private readonly RewardVouchers $vouchers,
    ) {}

    /**
     * @param  array<string, mixed>  $cart  the cart check's result
     * @param  array{food_minor: int, delivery_minor: int}|null  $offer
     * @return array{
     *     plus: array{member: bool, subscription_id: ?int, applies: bool, reason: ?string, amount_minor: int, parts: array{delivery: int, small_order: int, busy: int}, free_deliveries_left: ?int, would_save_minor: int},
     *     voucher: ?RewardVoucher,
     *     voucher_minor: int,
     *     total_minor: int
     * }
     */
    public function quote(?Customer $customer, Branch $branch, array $cart, ?array $offer, bool $lock = false): array
    {
        $pickup = ($cart['fulfilment'] ?? CartValidator::DELIVERY) === CartValidator::PICKUP;
        $fees = [
            'delivery' => max(0, (int) $cart['delivery_fee_centimes'] - (int) ($offer['delivery_minor'] ?? 0)),
            'small_order' => (int) $cart['small_order_fee_centimes'],
            'busy' => (int) $cart['busy_fee_centimes'],
        ];

        $plus = $this->plus->forCheckout(
            $customer === null ? null : (int) $customer->id,
            $branch->getAttribute('city_id') === null ? null : (string) City::query()->whereKey($branch->getAttribute('city_id'))->value('public_id'),
            $branch->getAttribute('delivery_zone_id') === null ? null : (string) DeliveryZone::query()->whereKey($branch->getAttribute('delivery_zone_id'))->value('public_id'),
            max(0, (int) $cart['subtotal_centimes'] - (int) ($offer['food_minor'] ?? 0)),
            (string) $cart['currency'],
            $pickup,
            $fees,
        );

        $leftToPay = $fees['delivery'] - ($plus['applies'] ? $plus['parts']['delivery'] : 0);
        $voucher = $customer === null || $pickup || $leftToPay <= 0 ? null : $this->vouchers->next((int) $customer->id, $lock);
        $voucherMinor = $voucher === null ? 0 : $leftToPay;
        $plusMinor = $plus['applies'] ? $plus['amount_minor'] : 0;

        return [
            'plus' => $plus,
            'voucher' => $voucher,
            'voucher_minor' => $voucherMinor,
            'total_minor' => $plusMinor + $voucherMinor,
        ];
    }
}
