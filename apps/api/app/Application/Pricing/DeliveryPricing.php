<?php

declare(strict_types=1);

namespace App\Application\Pricing;

use App\Application\Money\ExchangeRates;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Money;
use App\Models\Branch;
use App\Models\City;
use App\Models\DeliveryFeeRule;
use App\Models\TaxRate;
use Illuminate\Support\Collection;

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
     * small_order_threshold_centimes is the subtotal under which the
     * small-order fee is charged, null when no small-order fee applies.
     *
     * @param  Collection<int, DeliveryFeeRule>|null  $activeRules  every active rule, read once by a
     *                                                              caller pricing many branches (the restaurant list)
     * @return array{
     *     delivery_fee_centimes: int,
     *     small_order_fee_centimes: int,
     *     minimum_order_centimes: ?int,
     *     small_order_threshold_centimes: ?int,
     *     rule_id: ?string,
     * }
     */
    public function fees(Branch $branch, int $rings, int $subtotalCentimes, Currency|string $currency = Currency::CDF, ?Collection $activeRules = null): array
    {
        $currency = $currency instanceof Currency ? $currency : Currency::from($currency);
        $rule = $this->ruleFor($branch, $activeRules);

        if ($rule === null) {
            $fee = (int) config('orders.delivery_fee_base_centimes')
                + ($rings * (int) config('orders.delivery_fee_per_ring_centimes'));

            // Capped (audit NF-025): a fee that grows without limit is
            // never what a customer agreed to.
            $fee = min($fee, (int) config('orders.delivery_fee_max_centimes'));

            return [
                // The configured fee is in francs; another currency gets it
                // converted, never added as the same money (audit G-122).
                'delivery_fee_centimes' => $this->in($fee, (string) config('orders.fee_currency', 'CDF'), $currency),
                'small_order_fee_centimes' => 0,
                'minimum_order_centimes' => null,
                'small_order_threshold_centimes' => null,
                'rule_id' => null,
            ];
        }

        // Every amount on the rule is in the rule's currency. Converted
        // first, so the comparisons below compare the same money.
        $from = (string) ($rule->getAttribute('currency') ?? 'CDF');
        $threshold = $rule->small_order_threshold_centimes === null ? null : $this->in($rule->small_order_threshold_centimes, $from, $currency);
        $minimum = $rule->minimum_order_centimes === null ? null : $this->in($rule->minimum_order_centimes, $from, $currency);
        $smallOrderFee = 0;

        if ($threshold !== null
            && $rule->small_order_fee_centimes !== null
            && $subtotalCentimes < $threshold) {
            $smallOrderFee = $this->in($rule->small_order_fee_centimes, $from, $currency);
        }

        return [
            'delivery_fee_centimes' => $this->in($this->ruleFee($rule, $rings), $from, $currency),
            'small_order_fee_centimes' => $smallOrderFee,
            'minimum_order_centimes' => $minimum,
            // A threshold with no fee to charge under it charges nothing.
            'small_order_threshold_centimes' => ($rule->small_order_fee_centimes ?? 0) > 0 ? $threshold : null,
            'rule_id' => $rule->public_id,
        ];
    }

    /**
     * An amount in $from, in the order's currency.
     *
     * At the administrators' rate in force now. With no rate the cart is
     * refused (EXCHANGE_RATE_MISSING) rather than priced with a guess.
     */
    private function in(int $minor, string $from, Currency $to): int
    {
        if ($minor === 0 || $from === $to->value) {
            return $minor;
        }

        return app(ExchangeRates::class)->convert(Money::of($minor, $from), $to)->minor;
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

    /**
     * The branch's zone's own active rule, else the default one.
     *
     * @param  Collection<int, DeliveryFeeRule>|null  $activeRules  every active rule, already read
     */
    public function ruleFor(Branch $branch, ?Collection $activeRules = null): ?DeliveryFeeRule
    {
        if ($activeRules !== null) {
            return ($branch->delivery_zone_id === null ? null : $activeRules->first(
                fn (DeliveryFeeRule $rule): bool => $rule->delivery_zone_id !== null && (int) $rule->delivery_zone_id === (int) $branch->delivery_zone_id,
            )) ?? $activeRules->first(fn (DeliveryFeeRule $rule): bool => $rule->delivery_zone_id === null);
        }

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
        /*
         * The branch's city record (audit G-117): its name and country are
         * what an administrator picks a tax rate by. A branch without one is
         * in the default country, with no city rate.
         */
        $cityModel = $branch->getRelationValue('city');
        $country = strtoupper((string) ($cityModel instanceof City ? $cityModel->getAttribute('country_code') : 'CD'));
        $city = trim((string) ($cityModel instanceof City ? $cityModel->getAttribute('name') : ''));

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
        // The platform cap is in francs: in the rule's own money for the comparison.
        $cap = $rule->max_fee_centimes ?? $this->in(
            (int) config('orders.delivery_fee_max_centimes'),
            (string) config('orders.fee_currency', 'CDF'),
            Currency::from((string) ($rule->getAttribute('currency') ?? 'CDF')),
        );

        return min($fee, $cap);
    }
}
