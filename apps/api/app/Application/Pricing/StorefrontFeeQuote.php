<?php

declare(strict_types=1);

namespace App\Application\Pricing;

use App\Application\Restaurants\StorefrontFees;
use App\Domain\Providers\H3Index;
use App\Models\Branch;
use Throwable;

/**
 * Answers the Catalogue's StorefrontFees port (QA TL-029) from the same
 * fee rules checkout uses.
 */
final class StorefrontFeeQuote implements StorefrontFees
{
    public function __construct(
        private readonly DeliveryPricing $pricing,
        private readonly H3Index $h3,
    ) {}

    public function for(Branch $branch): array
    {
        try {
            // Zero rings: the fee next door, the least anyone pays. A
            // subtotal no small-order fee applies to.
            $fees = $this->pricing->fees($branch, 0, PHP_INT_MAX, (string) ($branch->getAttribute('currency') ?? 'CDF'));

            return [
                'delivery_fee_from_centimes' => $fees['delivery_fee_centimes'],
                'minimum_order_centimes' => $fees['minimum_order_centimes'],
            ];
        } catch (Throwable) {
            return ['delivery_fee_from_centimes' => null, 'minimum_order_centimes' => null];
        }
    }

    public function forDropoff(Branch $branch, string $cell): array
    {
        try {
            // The same distance checkout prices by (CartValidator::ringsTo),
            // and a subtotal no small-order fee applies to.
            $rings = $this->h3->gridDistance((string) $branch->h3_cell, $cell);
            $fees = $this->pricing->fees($branch, $rings, PHP_INT_MAX, (string) ($branch->getAttribute('currency') ?? 'CDF'));
            $rule = $this->pricing->ruleFor($branch);
            $threshold = $rule?->small_order_threshold_centimes;
            $smallFee = $rule?->small_order_fee_centimes;

            return [
                'delivery_fee_centimes' => $fees['delivery_fee_centimes'],
                'minimum_order_centimes' => $fees['minimum_order_centimes'],
                // Only when both are set and in the branch's money: a
                // threshold in another currency is left to checkout.
                'small_order_threshold_centimes' => $threshold !== null && $smallFee !== null && $this->sameMoney($rule?->getAttribute('currency'), $branch) ? $threshold : null,
                'small_order_fee_centimes' => $threshold !== null && $smallFee !== null && $this->sameMoney($rule?->getAttribute('currency'), $branch) ? $smallFee : null,
            ];
        } catch (Throwable) {
            return [
                'delivery_fee_centimes' => null,
                'minimum_order_centimes' => null,
                'small_order_threshold_centimes' => null,
                'small_order_fee_centimes' => null,
            ];
        }
    }

    private function sameMoney(mixed $ruleCurrency, Branch $branch): bool
    {
        return (string) ($ruleCurrency ?? 'CDF') === (string) ($branch->getAttribute('currency') ?? 'CDF');
    }
}
