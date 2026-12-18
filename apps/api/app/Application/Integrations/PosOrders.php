<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Application\Audit\AuditLogger;
use App\Application\Orders\KitchenEstimate;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Order;
use App\Models\PartnerApp;
use App\Models\PosConnection;
use App\Models\PosOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a POS does to an order (docs/integrations/pos-api.md, "Orders"):
 * accept it (with its preparation time), refuse it (with a reason), and move
 * it through the kitchen stages.
 *
 * Every change goes through the order state machine, like a tap in the
 * kitchen portal, with no person as actor and "POS: <provider>" as why. The
 * POS can do what the kitchen can, no more: the driver's stages stay the
 * driver's. Repeating a call that already happened is not an error.
 *
 * On a sandbox location the orders are the made-up ones from "Simulate
 * order": the same rules apply to them, nothing real changes, and the POS
 * gets the order.updated / order.cancelled events it would get in
 * production.
 */
final class PosOrders
{
    public const STATUSES = ['preparing', 'ready', 'picked_up'];

    /** The stages in kitchen order, to step through them. */
    private const PATH = ['placed', 'accepted', 'preparing', 'ready'];

    public function __construct(
        private readonly OrderStateMachine $machine,
        private readonly PosWebhooks $webhooks,
        private readonly AuditLogger $audit,
        private readonly KitchenEstimate $estimates,
    ) {}

    /** @return array<string, mixed> */
    public function show(PosConnection $connection, string $orderId): array
    {
        if ($connection->isSandbox()) {
            return $this->sandboxOrder($connection, $orderId)->sandbox_payload ?? [];
        }

        [$order, $link] = $this->real($connection, $orderId);

        return PosPayloads::order($order, $link);
    }

    /**
     * Orders of the location, most recently changed first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(PosConnection $connection, ?string $status, ?Carbon $since, int $limit): array
    {
        if ($connection->isSandbox()) {
            return PosOrder::query()->where('pos_connection_id', $connection->id)->whereNotNull('sandbox_id')
                ->when($since !== null, fn ($q) => $q->where('updated_at', '>=', $since))
                ->when($status !== null, fn ($q) => $q->where('sandbox_status', $status))
                ->orderByDesc('updated_at')->limit($limit)->get()
                ->map(fn (PosOrder $o): array => $o->sandbox_payload ?? [])->values()->all();
        }

        return Order::query()
            ->where('branch_id', $connection->branch_id)
            ->visibleToRestaurant()
            ->where('status', '!=', OrderStatus::Scheduled->value)
            ->when($since !== null, fn ($q) => $q->where('updated_at', '>=', $since))
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByDesc('updated_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Order $order): array => PosPayloads::order($order, PosOrder::query()->where('order_id', $order->id)->first()))
            ->values()->all();
    }

    /** @return array<string, mixed> the order after the change */
    public function accept(PosConnection $connection, string $orderId, ?int $prepMinutes, ?string $posOrderId): array
    {
        $estimate = $prepMinutes === null ? null : now()->addMinutes($prepMinutes);

        if ($connection->isSandbox()) {
            $link = $this->sandboxOrder($connection, $orderId);
            $this->sandboxMove($link, 'accepted');
            $link->forceFill(['accepted_at' => $link->accepted_at ?? now(), 'prep_minutes' => $prepMinutes ?? $link->prep_minutes,
                'estimated_ready_at' => $estimate ?? $link->estimated_ready_at, 'pos_order_id' => $posOrderId ?? $link->pos_order_id,
                'last_pos_status' => 'accepted'])->save();

            return $this->sandboxChanged($connection, $link, PosPayloads::ORDER_UPDATED, 'placed');
        }

        [$order, $link] = $this->real($connection, $orderId);

        DB::transaction(function () use ($connection, $order, $link, $prepMinutes, $estimate, $posOrderId): void {
            if ($order->status === OrderStatus::Placed) {
                $this->machine->transition($order, OrderStatus::Accepted, null, $this->who($connection),
                    guard: fn (Order $current): bool => in_array($current->status, [OrderStatus::Placed, OrderStatus::Accepted], true));
            } elseif ($order->status === OrderStatus::Cancelled) {
                throw self::refused($order, 'accepted', __('This order was cancelled.'));
            }

            $link->forceFill([
                'accepted_at' => $link->accepted_at ?? now(),
                'prep_minutes' => $prepMinutes ?? $link->prep_minutes,
                'estimated_ready_at' => $estimate ?? $link->estimated_ready_at,
                'pos_order_id' => $posOrderId ?? $link->pos_order_id,
                'last_pos_status' => 'accepted',
            ])->save();

            $this->audit->record('order.accepted_by_pos', $order, null, $this->who($connection), after: ['prep_minutes' => $prepMinutes, 'pos_order_id' => $posOrderId]);

            // The kitchen's minutes move the customer's arrival window and
            // the lock-screen card (close-out). Accepting again with new
            // minutes ("10 more") counts from now.
            if ($prepMinutes !== null) {
                $this->estimates->record($order->fresh() ?? $order, $prepMinutes);
            }
        });

        return PosPayloads::order($order->fresh() ?? $order, $link->fresh());
    }

    /**
     * The kitchen is running late: the ready time (and the customer's
     * arrival time) moves by these minutes. Only while it is accepted or
     * being prepared.
     *
     * @return array<string, mixed> the order after the change
     */
    public function delay(PosConnection $connection, string $orderId, int $extraMinutes): array
    {
        if ($connection->isSandbox()) {
            $link = $this->sandboxOrder($connection, $orderId);
            $from = (string) $link->sandbox_status;

            if (! in_array($from, ['accepted', 'preparing'], true)) {
                throw self::refusedValue($from, 'delayed', __('Only an accepted order, or one being prepared, can be delayed.'));
            }

            $base = $link->estimated_ready_at !== null && $link->estimated_ready_at->isFuture() ? $link->estimated_ready_at->copy() : now();
            $link->forceFill(['estimated_ready_at' => $base->addMinutes($extraMinutes)])->save();
            $payload = $this->sandboxChanged($connection, $link, PosPayloads::ORDER_UPDATED, $from);
            $this->webhooks->queue($connection, PosPayloads::ORDER_UPDATED,
                ['change' => ['type' => 'estimate', 'delay_minutes' => $extraMinutes], 'order' => $payload], (string) $link->sandbox_id);

            return $payload;
        }

        [$order, $link] = $this->real($connection, $orderId);

        DB::transaction(function () use ($connection, $order, $link, $extraMinutes): void {
            if (! $this->estimates->delay($order, $extraMinutes)) {
                throw self::refused($order, 'delayed', __('Only an accepted order, or one being prepared, can be delayed.'));
            }

            $fresh = $order->fresh() ?? $order;
            $link->forceFill(['estimated_ready_at' => $fresh->getAttribute('estimated_ready_at'), 'prep_minutes' => $fresh->getAttribute('preparation_minutes')])->save();
            $this->audit->record('order.delayed_by_pos', $order, null, $this->who($connection), after: ['delay_minutes' => $extraMinutes]);
        });

        return PosPayloads::order($order->fresh() ?? $order, $link->fresh());
    }

    /** @return array<string, mixed> */
    public function reject(PosConnection $connection, string $orderId, string $reason, ?string $note): array
    {
        $code = CancellationReason::from($reason);

        if ($connection->isSandbox()) {
            $link = $this->sandboxOrder($connection, $orderId);
            $from = (string) $link->sandbox_status;
            $this->sandboxMove($link, 'cancelled');
            $payload = $link->sandbox_payload ?? [];
            $payload['cancellation'] = ['code' => $code->value, 'message' => $code->message()];
            $payload['cancelled_at'] = now()->toIso8601String();
            $link->forceFill(['sandbox_payload' => $payload, 'rejected_at' => now(), 'last_pos_status' => 'rejected'])->save();

            return $this->sandboxChanged($connection, $link, PosPayloads::ORDER_CANCELLED, $from);
        }

        [$order, $link] = $this->real($connection, $orderId);

        if ($order->status === OrderStatus::Cancelled) {
            return PosPayloads::order($order, $link);
        }

        $notWithDriver = function (Order $current): bool {
            if (in_array($current->status, [OrderStatus::PickedUp, OrderStatus::Delivered], true)) {
                throw self::refused($current, 'cancelled', __('The driver already has this order. Contact TastyLife support to cancel it.'));
            }

            return true;
        };
        $notWithDriver($order);

        DB::transaction(function () use ($connection, $order, $link, $code, $note, $notWithDriver): void {
            $why = trim((string) $note) !== '' ? mb_substr($this->who($connection).': '.trim((string) $note), 0, 500) : $this->who($connection);
            $this->machine->transition($order, OrderStatus::Cancelled, null, $why, $code, $notWithDriver);
            $link->forceFill(['rejected_at' => now(), 'last_pos_status' => 'rejected'])->save();
            $this->audit->record('order.cancelled_by_restaurant', $order, null, $why, after: ['code' => $code->value, 'by' => 'pos']);
        });

        return PosPayloads::order($order->fresh() ?? $order, $link->fresh());
    }

    /** @return array<string, mixed> */
    public function status(PosConnection $connection, string $orderId, string $status, ?string $posOrderId): array
    {
        if ($connection->isSandbox()) {
            $link = $this->sandboxOrder($connection, $orderId);
            $from = (string) $link->sandbox_status;
            $pickup = ($link->sandbox_payload['fulfilment'] ?? 'delivery') === 'pickup';
            $target = $status === 'picked_up' ? ($pickup ? 'delivered' : null) : $status;

            if ($target === null) {
                throw self::refusedValue($from, 'picked_up', __('The driver confirms pickup in the driver app; a POS can mark only a pickup order as collected.'));
            }

            $this->sandboxMove($link, $target);
            $link->forceFill(['last_pos_status' => $status, 'pos_order_id' => $posOrderId ?? $link->pos_order_id])->save();

            return $this->sandboxChanged($connection, $link, PosPayloads::ORDER_UPDATED, $from);
        }

        [$order, $link] = $this->real($connection, $orderId);

        DB::transaction(function () use ($connection, $order, $link, $status, $posOrderId): void {
            if ($status === 'picked_up') {
                if (! $order->isPickup()) {
                    throw self::refused($order, 'picked_up', __('The driver confirms pickup in the driver app; a POS can mark only a pickup order as collected.'));
                }

                $this->stepTo($connection, $order, OrderStatus::Ready);
                $current = Order::query()->findOrFail($order->id);
                if ($current->status !== OrderStatus::Delivered) {
                    $this->machine->transition($current, OrderStatus::Delivered, null, 'Collected by the customer ('.$this->who($connection).')');
                }
            } else {
                $this->stepTo($connection, $order, OrderStatus::from($status));
            }

            $link->forceFill(['last_pos_status' => $status, 'pos_order_id' => $posOrderId ?? $link->pos_order_id,
                'accepted_at' => $link->accepted_at ?? now()])->save();
        });

        return PosPayloads::order($order->fresh() ?? $order, $link->fresh());
    }

    /**
     * Moves the order forward to $target one kitchen stage at a time (a POS
     * that says "preparing" for a new order accepted it too). An order
     * already there, or past it, is left as it is.
     */
    private function stepTo(PosConnection $connection, Order $order, OrderStatus $target): void
    {
        $current = Order::query()->findOrFail($order->id);
        $at = array_search($current->status->value, self::PATH, true);
        $goal = array_search($target->value, self::PATH, true);

        if ($current->status === OrderStatus::Cancelled) {
            throw self::refused($current, $target->value, __('This order was cancelled.'));
        }

        // Past the kitchen stages already (with the driver, or collected): nothing to do.
        if ($at === false || $goal === false || $at >= $goal) {
            return;
        }

        foreach (array_slice(self::PATH, $at + 1, $goal - $at) as $next) {
            $this->machine->transition($current, OrderStatus::from($next), null, $this->who($connection));
        }
    }

    /** @return array{0: Order, 1: PosOrder} */
    private function real(PosConnection $connection, string $orderId): array
    {
        $order = Order::query()->where('public_id', $orderId)->where('branch_id', $connection->branch_id)->visibleToRestaurant()->first();

        if ($order === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        // An order placed before the connection, or never sent: the POS may still act on it.
        $link = PosOrder::query()->firstOrCreate(['order_id' => $order->id], ['pos_connection_id' => $connection->id]);

        return [$order, $link];
    }

    private function sandboxOrder(PosConnection $connection, string $orderId): PosOrder
    {
        return PosOrder::query()->where('pos_connection_id', $connection->id)->where('sandbox_id', $orderId)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    /** The same moves as a real order, on the made-up one. */
    private function sandboxMove(PosOrder $link, string $target): void
    {
        $from = (string) $link->sandbox_status;

        if ($from === $target) {
            return;
        }

        $pickup = ($link->sandbox_payload['fulfilment'] ?? 'delivery') === 'pickup';
        $at = array_search($from, self::PATH, true);
        $goal = array_search($target, self::PATH, true);

        // Collected already: a late kitchen stage is not an error, as in production.
        if ($from === 'delivered' && $goal !== false) {
            return;
        }

        $allowed = match (true) {
            $from === 'cancelled', $from === 'delivered' => false,
            $target === 'cancelled' => true,
            $target === 'delivered' => $pickup && $at !== false,
            default => $at !== false && $goal !== false && $goal > $at,
        };

        if (! $allowed) {
            // Already past it is not an error, as in production.
            if ($at !== false && $goal !== false && $goal < $at) {
                return;
            }

            throw self::refusedValue($from, $target);
        }

        $payload = $link->sandbox_payload ?? [];
        $payload['status'] = $target;
        $stamp = ['accepted' => 'accepted_at', 'ready' => 'ready_at', 'delivered' => 'delivered_at', 'cancelled' => 'cancelled_at'][$target] ?? null;
        if ($stamp !== null) {
            $payload[$stamp] ??= now()->toIso8601String();
        }
        if ($target !== 'cancelled' && ($payload['accepted_at'] ?? null) === null) {
            $payload['accepted_at'] = now()->toIso8601String();
        }

        $link->forceFill(['sandbox_status' => $target, 'sandbox_payload' => $payload])->save();
    }

    /** @return array<string, mixed> */
    private function sandboxChanged(PosConnection $connection, PosOrder $link, string $type, string $from): array
    {
        $payload = $link->sandbox_payload ?? [];
        $payload['pos_order_id'] = $link->pos_order_id;
        $payload['estimated_ready_at'] = $link->estimated_ready_at?->toIso8601String();
        $link->forceFill(['sandbox_payload' => $payload])->save();

        if ($from !== ($payload['status'] ?? null)) {
            $this->webhooks->queue($connection, $type,
                $type === PosPayloads::ORDER_UPDATED ? ['change' => ['type' => 'status', 'from' => $from, 'to' => $payload['status'] ?? null], 'order' => $payload] : ['order' => $payload],
                (string) $link->sandbox_id);
        }

        return $payload;
    }

    private function who(PosConnection $connection): string
    {
        return 'POS: '.(string) (PartnerApp::query()->whereKey($connection->partner_app_id)->value('name') ?? 'integration');
    }

    private static function refused(Order $order, string $to, ?string $hint = null): DomainException
    {
        return self::refusedValue($order->status->value, $to, $hint);
    }

    private static function refusedValue(string $from, string $to, ?string $hint = null): DomainException
    {
        return DomainException::of(ErrorCode::InvalidStageTransition, array_filter([
            'from' => $from,
            'to' => $to,
            'hint' => $hint,
        ]), $hint);
    }
}
