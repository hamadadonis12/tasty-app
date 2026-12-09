<?php

declare(strict_types=1);

namespace App\Application\Events;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboxMessage;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\Tracing\Trace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The domain events TastyLife announces, written to the outbox (audits G-87,
 * G-181).
 *
 * Each method is called inside the transaction that makes the change, so the
 * event exists exactly when the change does. `php artisan outbox:relay`
 * publishes it afterwards, at least once and in order per key. The formats
 * are versioned JSON Schemas in docs/events; a test checks every message
 * written here against them (audit G-95).
 *
 * Only public ids leave the API, never database ids, and no personal data
 * beyond what a consumer needs to act (no names, phone numbers or addresses).
 *
 * The realtime feed and push notifications are separate and unchanged: they
 * are for people's screens, these are for other systems.
 */
final class DomainEvents
{
    /** The envelope format every event shares (docs/events/envelope.v1). */
    public const ENVELOPE = 1;

    /** Event type => [topic suffix, schema version]. */
    public const TYPES = [
        'order.placed' => ['orders', 1],
        'order.status_changed' => ['orders', 1],
        'delivery.created' => ['deliveries', 1],
        'delivery.assigned' => ['deliveries', 1],
        'delivery.stage_changed' => ['deliveries', 1],
        'driver.kyc_status_changed' => ['drivers', 1],
        'payment.status_changed' => ['payments', 1],
    ];

    public function orderPlaced(Order $order): void
    {
        $branch = $this->branchOf($order);

        $this->record('order.placed', 'order', (string) $order->public_id, (string) $order->public_id, lockOrderId: (int) $order->id, data: [
            'order_id' => (string) $order->public_id,
            'reference' => (string) $order->reference,
            'branch_id' => (string) $branch?->getAttribute('public_id'),
            'restaurant_id' => (string) $this->restaurantOf($branch)?->getAttribute('public_id'),
            'customer_id' => (string) Customer::query()->whereKey($order->customer_id)->value('public_id'),
            'currency' => (string) ($order->currency ?? 'CDF'),
            'subtotal_centimes' => (int) $order->subtotal_centimes,
            'delivery_fee_centimes' => (int) $order->delivery_fee_centimes,
            // The other parts of the total, so a consumer can add it up (G-124).
            'busy_fee_centimes' => (int) ($order->getAttribute('busy_fee_centimes') ?? 0),
            'small_order_fee_centimes' => (int) ($order->getAttribute('small_order_fee_centimes') ?? 0),
            'tax_centimes' => (int) ($order->getAttribute('tax_centimes') ?? 0),
            'tax_inclusive' => (bool) $order->getAttribute('tax_inclusive'),
            'discount_centimes' => (int) $order->discount_centimes,
            'total_centimes' => (int) $order->total_centimes,
            // The driver's tip, apart from the total (tracker #54).
            'tip_centimes' => (int) ($order->getAttribute('tip_centimes') ?? 0),
            'items' => OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get()
                ->map(fn (OrderItem $item): array => [
                    'menu_item_id' => $item->menu_item_id === null ? null : (string) DB::table('menu_items')->where('id', $item->menu_item_id)->value('public_id'),
                    'name' => (string) $item->name,
                    'quantity' => (int) $item->quantity,
                    'unit_price_centimes' => (int) $item->unit_price_centimes,
                    'line_total_centimes' => (int) $item->line_total_centimes,
                ])->values()->all(),
            'placed_at' => ($order->placed_at ?? now())->toIso8601ZuluString(),
            // An order for later (G-124): the slot chosen.
            'scheduled_for' => $order->getAttribute('scheduled_for')?->toIso8601ZuluString(),
        ]);
    }

    public function orderStatusChanged(Order $order, string $from, string $to, ?User $actor = null): void
    {
        $this->record('order.status_changed', 'order', (string) $order->public_id, (string) $order->public_id, lockOrderId: (int) $order->id, data: [
            'order_id' => (string) $order->public_id,
            'reference' => (string) $order->reference,
            'branch_id' => (string) $this->branchOf($order)?->getAttribute('public_id'),
            'from' => $from,
            'to' => $to,
            'cancellation_code' => $to === 'cancelled' ? $order->getAttribute('cancellation_code') : null,
            'actor' => $this->actor($actor),
        ]);
    }

    public function deliveryCreated(Delivery $delivery): void
    {
        $orderId = $this->orderPublicId($delivery);

        $this->record('delivery.created', 'delivery', (string) $delivery->public_id, $orderId, lockOrderId: (int) $delivery->order_id, data: [
            'delivery_id' => (string) $delivery->public_id,
            'order_id' => $orderId,
            'stage' => $delivery->getAttribute('stage') instanceof \BackedEnum ? (string) $delivery->getAttribute('stage')->value : (string) $delivery->getAttribute('stage'),
            'payout_centimes' => (int) $delivery->payout_centimes,
            // The currency the payout is in (audit NF-050).
            'payout_currency' => (string) ($delivery->getAttribute('payout_currency') ?? 'CDF'),
        ]);
    }

    public function deliveryAssigned(Delivery $delivery): void
    {
        $orderId = $this->orderPublicId($delivery);

        $this->record('delivery.assigned', 'delivery', (string) $delivery->public_id, $orderId, lockOrderId: (int) $delivery->order_id, data: [
            'delivery_id' => (string) $delivery->public_id,
            'order_id' => $orderId,
            'driver_id' => (string) Driver::query()->whereKey($delivery->driver_id)->value('public_id'),
        ]);
    }

    /**
     * @param  'driver'|'admin'|'system'  $actorType
     */
    public function deliveryStageChanged(Delivery $delivery, string $from, string $to, string $actorType): void
    {
        $orderId = $this->orderPublicId($delivery);

        $this->record('delivery.stage_changed', 'delivery', (string) $delivery->public_id, $orderId, lockOrderId: (int) $delivery->order_id, data: [
            'delivery_id' => (string) $delivery->public_id,
            'order_id' => $orderId,
            'driver_id' => $delivery->driver_id === null ? null : (string) Driver::query()->whereKey($delivery->driver_id)->value('public_id'),
            'from' => $from,
            'to' => $to,
            'actor' => ['type' => $actorType],
        ]);
    }

    public function driverKycStatusChanged(Driver $driver, string $from, string $to, ?User $actor = null): void
    {
        $this->record('driver.kyc_status_changed', 'driver', (string) $driver->public_id, (string) $driver->public_id, [
            'driver_id' => (string) $driver->public_id,
            'from' => $from,
            'to' => $to,
            'actor' => $this->actor($actor),
        ]);
    }

    public function paymentStatusChanged(Payment $payment, ?string $from, string $to): void
    {
        $orderId = (string) Order::query()->whereKey($payment->getAttribute('order_id'))->value('public_id');

        $this->record('payment.status_changed', 'payment', (string) $payment->getAttribute('public_id'), $orderId, lockOrderId: (int) $payment->getAttribute('order_id'), data: [
            'payment_id' => (string) $payment->getAttribute('public_id'),
            'order_id' => $orderId,
            'from' => $from,
            'to' => $to,
            'provider' => (string) $payment->getAttribute('provider'),
            'method' => $payment->getAttribute('method') instanceof \BackedEnum ? (string) $payment->getAttribute('method')->value : (string) $payment->getAttribute('method'),
            'amount_centimes' => (int) $payment->getAttribute('amount_centimes'),
            'currency' => (string) $payment->getAttribute('currency'),
            // What it pays for: the order, or a tip added after delivery (#54).
            'purpose' => (string) ($payment->getAttribute('purpose') ?? 'order'),
        ]);
    }

    public static function enabled(): bool
    {
        return (bool) config('events.outbox.enabled');
    }

    public static function topicFor(string $type): string
    {
        return config('events.outbox.topic_prefix', 'tastylife.').self::TYPES[$type][0];
    }

    /**
     * One outbox row. The key is the Kafka key: every event about one order
     * (its deliveries and payments included) shares the order's id, so a
     * consumer reading any one topic sees an order's story in order.
     *
     * The relay publishes a key's rows in id order, and an id is taken at
     * insert, not at commit. Two transactions writing events for the same
     * order under different locks (a delivery stage under the delivery's, a
     * kitchen move under the order's, a payment under the payment's) could
     * commit the other way round, and the later event was published first
     * (review F8). So an event about an order takes the order's row lock
     * before it is written: writers for one order queue, and ids follow
     * commits. Every caller already holds the delivery or the order, or
     * takes the order before the payment (docs/architecture/locking.md),
     * so this adds no new lock order.
     *
     * @param  array<string, mixed>  $data
     */
    private function record(string $type, string $aggregateType, string $aggregateId, string $key, array $data, ?int $lockOrderId = null): void
    {
        if (! self::enabled()) {
            return;
        }

        if ($lockOrderId !== null) {
            Order::query()->whereKey($lockOrderId)->lockForUpdate()->value('id');
        }

        $version = self::TYPES[$type][1];
        $eventId = (string) Str::uuid();
        $now = now();

        if (DB::transactionLevel() === 0) {
            // Still written - but the caller's change and this row are then
            // two commits, which is the gap the outbox exists to close.
            Log::warning('A domain event was recorded outside a transaction.', ['type' => $type]);
        }

        OutboxMessage::query()->create([
            'event_id' => $eventId,
            'topic' => self::topicFor($type),
            'type' => $type,
            'partition_key' => $key,
            'payload' => [
                'schema' => "{$type}.v{$version}",
                'envelope' => self::ENVELOPE,
                'id' => $eventId,
                'type' => $type,
                'version' => $version,
                'occurred_at' => $now->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                'aggregate' => ['type' => $aggregateType, 'id' => $aggregateId],
                'request_id' => Trace::requestId(),
                'data' => $data,
            ],
            'headers' => Trace::headers() + ['event-type' => $type],
            'status' => OutboxMessage::PENDING,
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
        ]);
    }

    /** @return array{type: string, id: string|null} */
    private function actor(?User $actor): array
    {
        return $actor === null
            ? ['type' => 'system', 'id' => null]
            : ['type' => 'user', 'id' => (string) $actor->getAttribute('public_id')];
    }

    private function branchOf(Order $order): ?Branch
    {
        $branch = $order->getRelationValue('branch');

        return $branch instanceof Branch ? $branch : Branch::withTrashed()->find($order->branch_id);
    }

    private function restaurantOf(?Branch $branch): ?Restaurant
    {
        if ($branch === null) {
            return null;
        }

        $restaurant = $branch->getRelationValue('restaurant');

        return $restaurant instanceof Restaurant ? $restaurant : Restaurant::query()->find($branch->getAttribute('restaurant_id'));
    }

    private function orderPublicId(Delivery $delivery): string
    {
        return (string) Order::query()->whereKey($delivery->order_id)->value('public_id');
    }
}
