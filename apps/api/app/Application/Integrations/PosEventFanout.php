<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Application\Partners\OutboxListener;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\PosConnection;
use App\Models\PosOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns TastyLife's domain events into POS events (docs/integrations/
 * pos-api.md, "Events"), for branches with an active production connection.
 *
 * Reads the same outbox rows as the partner webhooks, in the same
 * transaction (Partners\OutboxListener), and queues one delivery per event
 * on the connection's address (PosWebhooks), keyed by the outbox event's id
 * so an event read twice is queued once.
 *
 * - order.created: the first time an order is the restaurant's to cook:
 *   placed, and paid when paid by mobile money (an order waiting for its
 *   payment, or ordered for later, is sent when that changes).
 * - order.updated: any later status or payment change; order.cancelled.
 * - courier.assigned, courier.arrived (the driver is at the restaurant),
 *   courier.picked_up.
 * - store.status_changed: from tick(), comparing each branch's state with
 *   the last one sent - so opening and closing at the set hours are sent
 *   too, not only changes somebody makes.
 */
final class PosEventFanout implements OutboxListener
{
    public function __construct(
        private readonly PosWebhooks $webhooks,
        private readonly StoreControls $store,
    ) {}

    public function handle(Collection $rows): void
    {
        $relevant = $rows->filter(fn (OutboxMessage $row): bool => Str::isUuid((string) $row->getAttribute('partition_key'))
            && in_array((string) $row->getAttribute('type'), ['order.placed', 'order.status_changed', 'delivery.assigned', 'delivery.stage_changed', 'payment.status_changed'], true));

        if ($relevant->isEmpty()) {
            return;
        }

        $orders = Order::query()
            ->whereIn('public_id', $relevant->map(fn (OutboxMessage $row): string => (string) $row->getAttribute('partition_key'))->unique()->values())
            ->get()->keyBy(fn (Order $order): string => (string) $order->public_id);

        $connections = PosConnection::query()
            ->whereIn('branch_id', $orders->pluck('branch_id')->unique()->values())
            ->where('environment', PosConnection::PRODUCTION)
            ->where('status', PosConnection::ACTIVE)
            ->whereNull('removed_at')
            ->get()->keyBy('branch_id');

        if ($connections->isEmpty()) {
            return;
        }

        foreach ($relevant as $row) {
            $order = $orders->get((string) $row->getAttribute('partition_key'));
            $connection = $order instanceof Order ? $connections->get($order->branch_id) : null;

            if ($order instanceof Order && $connection instanceof PosConnection) {
                $this->one($row, $order, $connection);
            }
        }
    }

    private function one(OutboxMessage $row, Order $order, PosConnection $connection): void
    {
        $type = (string) $row->getAttribute('type');
        $data = (array) ($row->payload['data'] ?? []);
        $eventId = (string) $row->getAttribute('event_id');
        $link = PosOrder::query()->where('order_id', $order->id)->first();

        if ($link === null) {
            // Payment events about a tip are not about the order's cooking.
            if ($this->isTheRestaurants($order) && ($type !== 'payment.status_changed' || ($data['purpose'] ?? 'order') === 'order')) {
                $this->created($order, $connection, $eventId);
            }

            return;
        }

        $order->refresh();

        [$posType, $payload] = match ($type) {
            'order.status_changed' => ($data['to'] ?? null) === OrderStatus::Cancelled->value
                ? [PosPayloads::ORDER_CANCELLED, ['order' => PosPayloads::order($order, $link)]]
                : [PosPayloads::ORDER_UPDATED, ['change' => ['type' => 'status', 'from' => $data['from'] ?? null, 'to' => $data['to'] ?? null], 'order' => PosPayloads::order($order, $link)]],
            'payment.status_changed' => ($data['purpose'] ?? 'order') === 'order'
                ? [PosPayloads::ORDER_UPDATED, ['change' => ['type' => 'payment', 'from' => $data['from'] ?? null, 'to' => $data['to'] ?? null], 'order' => PosPayloads::order($order, $link)]]
                : [null, []],
            'delivery.assigned' => [PosPayloads::COURIER_ASSIGNED, PosPayloads::courier($order, $this->delivery($data))],
            'delivery.stage_changed' => match ($data['to'] ?? null) {
                DeliveryStage::AtRestaurant->value => [PosPayloads::COURIER_ARRIVED, PosPayloads::courier($order, $this->delivery($data))],
                DeliveryStage::PickedUp->value => [PosPayloads::COURIER_PICKED_UP, PosPayloads::courier($order, $this->delivery($data))],
                default => [null, []],
            },
            default => [null, []],
        };

        if ($posType !== null) {
            $this->webhooks->queue($connection, $posType, $payload, (string) $order->public_id, $eventId);
        }
    }

    /** Placed (not for later), not cancelled, and not waiting for a mobile-money payment. */
    private function isTheRestaurants(Order $order): bool
    {
        return ! $order->isAwaitingPayment()
            && ! in_array($order->status, [OrderStatus::Scheduled, OrderStatus::Cancelled], true);
    }

    private function created(Order $order, PosConnection $connection, string $eventId): void
    {
        $inserted = PosOrder::query()->insertOrIgnore([
            'pos_connection_id' => $connection->id,
            'order_id' => $order->id,
            'created_event_id' => $eventId,
            'sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Another worker sent it first.
        if ($inserted === 0) {
            return;
        }

        $link = PosOrder::query()->where('order_id', $order->id)->firstOrFail();
        $this->webhooks->queue($connection, PosPayloads::ORDER_CREATED, ['order' => PosPayloads::order($order, $link)], (string) $order->public_id, $eventId);
    }

    /** @param  array<string, mixed>  $data */
    private function delivery(array $data): ?Delivery
    {
        return Delivery::query()->where('public_id', (string) ($data['delivery_id'] ?? ''))->with(['driver.user', 'driver.activeVehicle'])->first();
    }

    /**
     * Sends store.status_changed for every active connection whose branch
     * changed state since the last one sent. At most once per
     * `pos.store_check_seconds` across all workers.
     */
    public function tick(): void
    {
        $every = max(5, (int) config('pos.store_check_seconds', 30));

        if (Cache::add('pos:prune', 1, 3600)) {
            $this->prune();
        }

        if (! Cache::add('pos:store-status-check', 1, $every)) {
            return;
        }

        $this->checkStores();
    }

    /**
     * Idempotency keys older than `pos.api.idempotency_hours` and menu
     * imports older than `pos.menu.keep_days`, in slices.
     *
     * @return int rows removed
     */
    public function prune(int $limit = 5_000): int
    {
        $keys = DB::delete('delete from pos_idempotency_keys where id in (select id from pos_idempotency_keys where created_at < ? order by id limit ?)',
            [now()->subHours(max(1, (int) config('pos.api.idempotency_hours', 24))), $limit]);
        $imports = DB::delete('delete from pos_menu_imports where id in (select id from pos_menu_imports where created_at < ? and status in (?, ?) order by id limit ?)',
            [now()->subDays(max(1, (int) config('pos.menu.keep_days', 30))), 'succeeded', 'failed', $limit]);

        return $keys + $imports;
    }

    /** @return int store changes sent */
    public function checkStores(): int
    {
        $sent = 0;

        PosConnection::query()
            ->where('status', PosConnection::ACTIVE)
            ->where('environment', PosConnection::PRODUCTION)
            ->whereNull('removed_at')
            ->whereNotNull('partner_webhook_endpoint_id')
            ->orderBy('id')
            ->chunkById(200, function (Collection $connections) use (&$sent): void {
                foreach ($connections as $connection) {
                    /** @var PosConnection $connection */
                    $branch = Branch::query()->with('restaurant')->find($connection->branch_id);

                    if (! $branch instanceof Branch) {
                        continue;
                    }

                    $state = $this->store->state($branch);
                    $previous = $connection->last_store_status;

                    if ($state['status'] === $previous) {
                        continue;
                    }

                    DB::transaction(function () use ($connection, $state, $previous, &$sent): void {
                        // Claimed with a guarded update, so two workers send it once.
                        $claimed = PosConnection::query()->whereKey($connection->id)
                            ->where(fn ($q) => $previous === null ? $q->whereNull('last_store_status') : $q->where('last_store_status', $previous))
                            ->update(['last_store_status' => $state['status'], 'last_store_status_at' => now(), 'updated_at' => now()]);

                        if ($claimed === 1) {
                            $this->webhooks->queue($connection, PosPayloads::STORE_STATUS_CHANGED, ['previous' => $previous] + $state, 'store');
                            $sent++;
                        }
                    });
                }
            });

        return $sent;
    }
}
