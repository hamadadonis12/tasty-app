<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * How many orders one customer may have on the way at the same time.
 *
 * A customer can order breakfast for the office and lunch for home at once,
 * as on other delivery apps; the cap only stops a runaway number of live
 * orders on one account (config orders.max_active_per_customer, 3 by
 * default). A double tap is not a second order: the idempotency key on each
 * order already turns a repeated Confirm into the same order.
 *
 * Asked in two places with the same answer: the price check, so checkout can
 * say so before Confirm, and the order transaction, under the customer lock,
 * which is the one that counts.
 */
final class ActiveOrderLimit
{
    /** Statuses that mean an order is still on its way. */
    public const ACTIVE = [
        OrderStatus::Placed,
        OrderStatus::Accepted,
        OrderStatus::Preparing,
        OrderStatus::Ready,
        OrderStatus::Dispatched,
        OrderStatus::PickedUp,
    ];

    /** The most orders on the way at once for one customer; at least 1. */
    public static function limit(): int
    {
        return max(1, (int) config('orders.max_active_per_customer', 3));
    }

    /**
     * The customer's orders on the way, newest first.
     *
     * @return Collection<int, Order>
     */
    public function activeOrders(Customer $customer): Collection
    {
        return Order::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', array_map(fn (OrderStatus $s): string => $s->value, self::ACTIVE))
            ->orderByDesc('id')
            ->get(['id', 'public_id', 'reference']);
    }

    /**
     * The price check's word on it: a `changes` entry when the customer
     * cannot order now, or null when they can.
     *
     * @return array<string, mixed>|null
     */
    public function change(Customer $customer): ?array
    {
        $active = $this->activeOrders($customer);

        if ($active->count() < self::limit()) {
            return null;
        }

        return [
            'type' => 'active_order_limit',
            'item' => '',
            'item_id' => null,
            'detail' => self::message(),
            'limit' => self::limit(),
            'orders' => self::refs($active),
        ];
    }

    /**
     * Refuse a new order when the customer already has the most allowed.
     * Call it under the customer's row lock so two checkouts cannot both
     * squeeze past the count.
     */
    public function assertRoom(Customer $customer): void
    {
        $active = $this->activeOrders($customer);

        if ($active->count() < self::limit()) {
            return;
        }

        $latest = $active->first();

        throw DomainException::of(ErrorCode::OrderAlreadyActive, [
            // The newest live order, so the app can offer to open it.
            'order_id' => $latest?->public_id,
            'reference' => $latest?->reference,
            'limit' => self::limit(),
            'orders' => self::refs($active),
        ], self::message());
    }

    /** The sentence the customer reads, in their language. */
    public static function message(): string
    {
        return trans_choice(
            'You already have an order on the way. You can order again once it has arrived.|You already have :count orders on the way. You can order again once one of them has arrived.',
            self::limit(),
        );
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return list<array{id: string, reference: string}>
     */
    private static function refs(Collection $orders): array
    {
        return $orders->map(fn (Order $o): array => [
            'id' => (string) $o->public_id,
            'reference' => (string) $o->reference,
        ])->values()->all();
    }
}
