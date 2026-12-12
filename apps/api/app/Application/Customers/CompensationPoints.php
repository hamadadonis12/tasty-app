<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Events\CompensationGranted;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\User;

/**
 * Points given back when a problem on an order is settled automatically
 * (package "After ordering"): the amount in francs, as points at their
 * spending value, on the ledger as 'compensation' against the order. The
 * customer sees "Made good for order TL-1042" in their points history.
 *
 * Refused (no points, pointsGiven stays null) for a deleted account or a
 * currency points are not kept in; the dispute then stays a case.
 */
final class CompensationPoints
{
    public function __construct(private readonly LoyaltyLedger $ledger) {}

    public function onCompensationGranted(CompensationGranted $event): void
    {
        $customer = Customer::query()->find($event->customerId);
        $login = $customer?->getAttribute('user_id') === null ? null : User::query()->find($customer->getAttribute('user_id'));

        if (! $customer instanceof Customer || ! $login instanceof User || $login->isDeleted() || $event->currency !== 'CDF') {
            return;
        }

        $points = $this->ledger->pointsFor($event->amountMinor);
        if ($points < 1) {
            return;
        }

        LoyaltyEntry::create([
            'customer_id' => $customer->id,
            'reason' => 'compensation',
            'points' => $points,
            'order_id' => $event->orderId,
            'note' => null,
            'occurred_at' => now(),
        ]);

        $event->pointsGiven = $points;
    }
}
