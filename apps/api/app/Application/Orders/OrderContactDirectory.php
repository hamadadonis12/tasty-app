<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Orders\OrderContactFacts;
use App\Domain\Orders\OrderContacts;
use App\Domain\Orders\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Ordering's answer to OrderContacts: an order's people and state. */
final class OrderContactDirectory implements OrderContacts
{
    public function byPublicId(string $publicId): ?OrderContactFacts
    {
        return self::facts(Order::query()->where('public_id', $publicId)->with(['branch', 'customer'])->first());
    }

    public function byId(int $id): ?OrderContactFacts
    {
        return self::facts(Order::query()->whereKey($id)->with(['branch', 'customer'])->first());
    }

    public function ofCustomerUser(int $userId, string $publicId): ?OrderContactFacts
    {
        return self::facts(Order::query()->where('public_id', $publicId)
            ->whereHas('customer', fn (Builder $c) => $c->where('user_id', $userId))
            ->with(['branch', 'customer'])->first());
    }

    private static function facts(?Order $order): ?OrderContactFacts
    {
        if ($order === null) {
            return null;
        }

        $status = $order->getAttribute('status');
        $customer = $order->getRelationValue('customer');
        $at = fn (mixed $v): ?CarbonImmutable => $v instanceof Carbon ? CarbonImmutable::instance($v) : null;

        return new OrderContactFacts(
            id: (int) $order->getKey(),
            publicId: (string) $order->getAttribute('public_id'),
            reference: (string) $order->getAttribute('reference'),
            branchId: (int) $order->getAttribute('branch_id'),
            branchName: (string) ($order->getRelationValue('branch')?->getAttribute('name') ?? ''),
            customerId: (int) $order->getAttribute('customer_id'),
            customerUserId: (int) ($customer?->getAttribute('user_id') ?? 0),
            customerName: (string) ($customer?->getAttribute('name') ?? ''),
            status: $status instanceof OrderStatus ? $status : OrderStatus::tryFrom((string) $status),
            deliveredAt: $at($order->getAttribute('delivered_at')),
            cancelledAt: $at($order->getAttribute('cancelled_at')),
        );
    }
}
