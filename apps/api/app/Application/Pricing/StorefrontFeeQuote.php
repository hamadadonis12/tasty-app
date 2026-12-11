<?php

declare(strict_types=1);

namespace App\Application\Pricing;

use App\Application\Restaurants\StorefrontFees;
use App\Models\Branch;
use Throwable;

/**
 * Answers the Catalogue's StorefrontFees port (QA TL-029) from the same
 * fee rules checkout uses.
 */
final class StorefrontFeeQuote implements StorefrontFees
{
    public function __construct(private readonly DeliveryPricing $pricing) {}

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
}
