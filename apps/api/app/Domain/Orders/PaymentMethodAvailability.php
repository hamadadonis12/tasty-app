<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Whether a way to pay can be taken now, asked by order placement before
 * anything is written (tracker CA-14).
 *
 * Ordering may not call Payments (docs/architecture/service-boundaries.md:
 * Payments depends on Ordering, not the other way round), so Ordering states
 * the question here and Payments answers it (PaymentOptions); the service
 * container joins the two.
 */
interface PaymentMethodAvailability
{
    public function isAvailable(OrderPaymentMethod $method, ?Authenticatable $user): bool;
}
