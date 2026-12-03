<?php

declare(strict_types=1);

namespace App\Application\Pricing;

use App\Models\Branch;
use App\Models\DeliveryFeeRule;
use App\Models\TaxRate;

/**
 * Delivery fees, minimum orders, small-order fees and tax, from data an
 * administrator sets (audit G-115).
 *
 * The fee rule is the branch's delivery zone's own rule, then the default
 * rule, then - when nobody has configured anything - the old values in
 * config/orders.php, so a platform with no rules prices exactly as before.
 * Tax is the branch's city rate, then its country rate, then none.
 *
 * Every number is in centimes and decided here, server-side.
 */
final class DeliveryPricing
{
    /**
     * What it costs to bring an order of this size this far.
     *
     * @return array{
     *     delivery_fee_centimes: int,
     *     small_order_fee_centimes: int,
     *     minimum_order_centimes: ?int,
     *     rule_id: ?string,
     * }
     */
    public function fees(Branch $branch, int $rings, int $subtotalCentimes): array
    {
        $rule = $this->ruleFor($branch);

        if ($rule === null) {
            $fee = (int) config('orders.delivery_fee_base_centimes')
                + ($rings * (int) config('orders.delivery_fee_per_ring_centimes'));

            return [
                // Capped (audit NF-025): a fee that grows without limit is
                // never what a customer agreed to.
                'delivery_fee_centimes' => min($fee, (int) config('orders.delivery_fee_max_centimes')),
                'small_order_fee_centimes' => 0,
                'minimum_order_centimes' => null,
                'rule_id' => null,
            ];
        }

        $smallOrderFee = 0;

        if ($rule->small_order_threshold_centimes !== null
            && $rule->small_order_fee_centimes !== null
            && $subtotalCentimes < $rule->small_order_threshold_centimes) {
            $smallOrderFee = $rule->small_order_fee_centimes;
        }

        return [
            'delivery_fee_centimes' => $this->ruleFee($rule, $rings),
            'small_order_fee_centimes' => $smallOrderFee,
            'minimum_order_centimes' => $rule->minimum_order_centimes,
            'rule_id' => $rule->public_id,
        ];
    }

    /**
     * Tax on what the customer is charged.
     *
     * Exclusive tax is added to the bill. Inclusive tax is already in the
     * prices, so it is shown on the receipt and nothing is added.
     *
     * @return array{tax_centimes: int, rate_basis_points: ?int, inclusive: bool, label: ?string}
     */
    public function tax(Branch $branch, int $subtotalCentimes, int $feesCentimes): array
    {
        $rate = $this->taxRateFor($branch);

        if ($rate === null || $rate->rate_basis_points === 0) {
            return ['tax_centimes' => 0, 'rate_basis_points' => null, 'inclusive' => false, 'label' => null];
        }

        $taxable = $subtotalCentimes + ($rate->applies_to_fees ? $feesCentimes : 0);

        return [
            'tax_centimes' => self::taxOn($taxable, $rate->rate_basis_points, $rate->inclusive),
            'rate_basis_points' => $rate->rate_basis_points,
            'inclusive' => $rate->inclusive,
            'label' => $rate->label,
        ];
    }

    /**
     * The tax in an amount, rounded to the nearest centime.
     *
     * Exclusive: the tax on top of the amount. Inclusive: the part of the
     * amount that is tax - 16% inclusive of 1,160 is 160, not 185.60.
     */
    public static function taxOn(int $amountCentimes, int $basisPoints, bool $inclusive): int
    {
        if ($amountCentimes <= 0 || $basisPoints <= 0) {
            return 0;
        }

        if ($inclusive) {
            return (int) round($amountCentimes - ($amountCentimes * 10000 / (10000 + $basisPoints)));
        }

        return (int) round($amountCentimes * $basisPoints / 10000);
    }

    public function ruleFor(Branch $branch): ?DeliveryFeeRule
    {
        if ($branch->delivery_zone_id !== null) {
            $zoneRule = DeliveryFeeRule::query()
                ->where('active', true)
                ->where('delivery_zone_id', $branch->delivery_zone_id)
                ->first();

            if ($zoneRule !== null) {
                return $zoneRule;
            }
        }

        return DeliveryFeeRule::query()
            ->where('active', true)
            ->whereNull('delivery_zone_id')
            ->first();
    }

    public function taxRateFor(Branch $branch): ?TaxRate
    {
        $country = strtoupper((string) ($branch->getAttribute('country_code') ?? 'CD'));
        $city = trim((string) ($branch->getAttribute('city') ?? ''));

        $rates = TaxRate::query()
            ->where('active', true)
            ->where('country_code', $country)
            ->get();

        if ($city !== '') {
            $cityRate = $rates->first(fn (TaxRate $rate): bool => $rate->city !== null
                && mb_strtolower($rate->city) === mb_strtolower($city));

            if ($cityRate !== null) {
                return $cityRate;
            }
        }

        return $rates->first(fn (TaxRate $rate): bool => $rate->city === null);
    }

    private function ruleFee(DeliveryFeeRule $rule, int $rings): int
    {
        $bands = $rule->distance_bands ?? [];

        if ($bands !== []) {
            usort($bands, fn (array $a, array $b): int => (int) $a['up_to_rings'] <=> (int) $b['up_to_rings']);

            foreach ($bands as $band) {
                if ($rings <= (int) $band['up_to_rings']) {
                    return (int) $band['fee_centimes'];
                }
            }

            // Further than the last band: the last band's price, never an
            // open-ended amount. Coverage decides whether it is delivered.
            return (int) end($bands)['fee_centimes'];
        }

        $fee = $rule->base_fee_centimes + ($rings * $rule->per_ring_centimes);
        $cap = $rule->max_fee_centimes ?? (int) config('orders.delivery_fee_max_centimes');

        return min($fee, $cap);
    }
}
