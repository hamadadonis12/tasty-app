<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\CancellationReason;
use App\Models\Delivery;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PosConnection;
use App\Models\PosOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What the POS receives: the event envelope and the order as a POS needs it
 * (docs/integrations/pos-api.md, "Events"). One shape for webhooks and for
 * GET /pos/locations/{location}/orders/{order}, so a POS that missed an
 * event reads exactly what it would have been sent.
 *
 * About the customer only the first name is sent - enough to call the order
 * at the counter - and of the delivery address only the area. Amounts are
 * whole centimes of the order's currency.
 */
final class PosPayloads
{
    /** Version of the POS event and payload formats ("pos.order.created.v1"). */
    public const VERSION = 1;

    public const ORDER_CREATED = 'order.created';

    public const ORDER_UPDATED = 'order.updated';

    public const ORDER_CANCELLED = 'order.cancelled';

    public const COURIER_ASSIGNED = 'courier.assigned';

    public const COURIER_ARRIVED = 'courier.arrived';

    public const COURIER_PICKED_UP = 'courier.picked_up';

    public const STORE_STATUS_CHANGED = 'store.status_changed';

    /** A menu push is done (succeeded or failed). Always sent: the POS asked for it. */
    public const MENU_IMPORT_FINISHED = 'menu.import_finished';

    /** A sample event a restaurant or an administrator sends with "Test". */
    public const TEST = 'test.ping';

    /** The events a restaurant may choose to send to its POS. */
    public const EVENT_TYPES = [
        self::ORDER_CREATED,
        self::ORDER_UPDATED,
        self::ORDER_CANCELLED,
        self::COURIER_ASSIGNED,
        self::COURIER_ARRIVED,
        self::COURIER_PICKED_UP,
        self::STORE_STATUS_CHANGED,
    ];

    /**
     * One event, as sent.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function envelope(PosConnection $connection, string $type, array $data, ?string $id = null): array
    {
        return [
            'schema' => 'pos.'.$type.'.v'.self::VERSION,
            'id' => $id ?? (string) Str::uuid(),
            'type' => $type,
            'version' => self::VERSION,
            'occurred_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'location_id' => $connection->public_id,
            'environment' => $connection->environment,
            'data' => $data,
        ];
    }

    /**
     * An order, as the POS reads it.
     *
     * @return array<string, mixed>
     */
    public static function order(Order $order, ?PosOrder $link = null): array
    {
        $order->loadMissing(['items.modifiers']);
        $customer = $order->customer?->getAttribute('name');
        $pickup = $order->isPickup();
        $code = $order->getAttribute('cancellation_code');

        return [
            'id' => (string) $order->public_id,
            'reference' => (string) $order->reference,
            'status' => $order->status->value,
            'fulfilment' => $pickup ? 'pickup' : 'delivery',
            'placed_at' => self::time($order->placed_at),
            'scheduled_for' => self::time($order->getAttribute('scheduled_for')),
            'accepted_at' => self::time($order->getAttribute('accepted_at')),
            'ready_at' => self::time($order->getAttribute('ready_at')),
            'delivered_at' => self::time($order->getAttribute('delivered_at')),
            'cancelled_at' => self::time($order->getAttribute('cancelled_at')),
            // What the POS said when it accepted (prep_minutes), and when that makes it ready.
            'estimated_ready_at' => self::time($link?->estimated_ready_at),
            'pos_order_id' => $link?->pos_order_id,
            'customer' => ['first_name' => self::firstName((string) $customer)],
            'items' => $order->items->sortBy('id')->map(fn (OrderItem $item): array => self::item($item))->values()->all(),
            'currency' => (string) ($order->getAttribute('currency') ?? 'CDF'),
            'totals' => [
                'subtotal_centimes' => (int) $order->subtotal_centimes,
                'delivery_fee_centimes' => (int) $order->delivery_fee_centimes,
                'small_order_fee_centimes' => (int) ($order->getAttribute('small_order_fee_centimes') ?? 0),
                'busy_fee_centimes' => (int) ($order->getAttribute('busy_fee_centimes') ?? 0),
                'tax_centimes' => (int) ($order->getAttribute('tax_centimes') ?? 0),
                'tax_inclusive' => (bool) $order->getAttribute('tax_inclusive'),
                'discount_centimes' => (int) ($order->getAttribute('discount_centimes') ?? 0),
                'adjusted_centimes' => (int) ($order->getAttribute('adjusted_centimes') ?? 0),
                'total_centimes' => (int) $order->total_centimes,
                // The driver's tip: not the restaurant's money, not in the total.
                'tip_centimes' => (int) ($order->getAttribute('tip_centimes') ?? 0),
            ],
            'payment' => [
                'method' => $order->paymentMethod()->value,
                // paid | awaiting_payment | cash_on_delivery | refund_required | refunded
                'status' => $order->paymentState(),
                'cash_to_collect_centimes' => $order->cashToCollect(),
            ],
            'delivery' => $pickup ? null : ['area' => $order->dropoffArea()],
            'cancellation' => $code === null ? null : [
                'code' => (string) $code,
                'message' => (CancellationReason::tryFrom((string) $code) ?? CancellationReason::Operations)->message(),
            ],
        ];
    }

    /**
     * The courier facts a restaurant sees: a first name and an initial, the
     * vehicle, when they expect to arrive. No phone number, no id.
     *
     * @return array<string, mixed>
     */
    public static function courier(Order $order, ?Delivery $delivery): array
    {
        $driver = $delivery?->driver;
        $name = $driver === null ? '' : (string) $driver->user?->getAttribute('name');
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        return [
            'order_id' => (string) $order->public_id,
            'reference' => (string) $order->reference,
            'stage' => $delivery?->stage instanceof DeliveryStage ? $delivery->stage->value : null,
            'courier' => $driver === null ? null : [
                'display_name' => trim(($parts[0] ?? '').(isset($parts[1]) ? ' '.mb_substr($parts[1], 0, 1).'.' : '')),
                'vehicle_type' => $driver->activeVehicle?->type->value,
            ],
            'pickup_eta_at' => self::time($delivery?->getAttribute('pickup_eta_at')),
        ];
    }

    /** @return array<string, mixed> */
    private static function item(OrderItem $item): array
    {
        $menuItem = $item->menu_item_id === null ? null : MenuItem::withTrashed()->find($item->menu_item_id, ['id', 'public_id', 'external_id']);
        $components = $item->getAttribute('components');

        return [
            'id' => (string) $item->getAttribute('public_id'),
            'menu_item_id' => $menuItem?->public_id,
            // The POS's own id for the dish, when its menu came from the POS.
            'plu' => $menuItem?->getAttribute('external_id'),
            'name' => (string) $item->name,
            'quantity' => (int) $item->quantity,
            'unit_price_centimes' => (int) $item->unit_price_centimes,
            'line_total_centimes' => (int) $item->line_total_centimes,
            'notes' => $item->notes,
            'options' => $item->modifiers->map(function ($modifier): array {
                $source = $modifier->menu_item_modifier_id === null ? null : MenuItemModifier::query()->find($modifier->menu_item_modifier_id, ['id', 'public_id', 'external_id']);

                return [
                    'option_id' => $source?->public_id,
                    'plu' => $source?->getAttribute('external_id'),
                    'name' => (string) $modifier->name,
                    'price_delta_centimes' => (int) $modifier->price_delta_centimes,
                ];
            })->values()->all(),
            // A combo's dishes (G-125).
            'components' => array_map(fn (array $c): array => [
                'name' => (string) ($c['name'] ?? ''),
                'quantity' => (int) ($c['quantity'] ?? 1),
            ], is_array($components) ? $components : []),
        ];
    }

    private static function firstName(string $name): string
    {
        return (preg_split('/\s+/', trim($name)) ?: [''])[0];
    }

    private static function time(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? Carbon::instance($value)->toIso8601String() : null;
    }
}
