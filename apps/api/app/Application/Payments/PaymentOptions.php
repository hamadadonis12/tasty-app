<?php

declare(strict_types=1);

namespace App\Application\Payments;

use App\Application\Features\FeatureFlags;
use App\Domain\Orders\OrderPaymentMethod;
use App\Domain\Orders\PaymentMethodAvailability;
use App\Domain\Payments\PaymentGateway;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The ways to pay a customer may choose at checkout (tracker CA-14).
 *
 * Cash is always offered. Mobile money is offered only when a gateway can
 * take it and the mobile-money flag is on for this customer - otherwise
 * choosing it would place an order nobody can pay. Whether payments are
 * simulated is said here too, so the app shows "nothing is charged" only
 * when that is true, and never in a build that takes real money.
 */
final class PaymentOptions implements PaymentMethodAvailability
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly FeatureFlags $flags,
    ) {}

    public function isAvailable(OrderPaymentMethod $method, ?Authenticatable $user): bool
    {
        // Only a customer account can have mobile money switched on for it.
        return ! $method->isPrepaid() || $this->mobileMoneyAvailable($user instanceof User ? $user : null);
    }

    public function mobileMoneyAvailable(?User $user): bool
    {
        return $this->gateway->acceptsPayments() && $this->flags->active('mobile-money-payments', $user);
    }

    /**
     * @return array{methods: list<array{id: string, label: string, prepaid: bool, available: bool}>, default_method: string, simulated: bool, payment_timeout_minutes: int}
     */
    public function forCustomer(?User $user): array
    {
        $mobileMoney = $this->mobileMoneyAvailable($user);

        return [
            'methods' => array_map(fn (OrderPaymentMethod $method): array => [
                'id' => $method->value,
                'label' => $method->label(),
                // Paid before the restaurant starts; cash is paid on arrival.
                'prepaid' => $method->isPrepaid(),
                'available' => ! $method->isPrepaid() || $mobileMoney,
            ], OrderPaymentMethod::cases()),
            'default_method' => OrderPaymentMethod::Cash->value,
            // True only where the gateway moves no money (local and testing).
            'simulated' => $mobileMoney && $this->gateway->isSimulated(),
            'payment_timeout_minutes' => (int) max(1, (int) config('payments.order_payment_timeout_minutes', 15)),
        ];
    }
}
