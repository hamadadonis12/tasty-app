<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Turning a validated cart into an order.
 *
 * Idempotent by construction: the customer's key is stored on the order under
 * a partial unique index, so a double tap, a retried request and an app that
 * reconnected and tried again all resolve to the same order rather than to
 * three. A check followed by an insert would not do - both requests pass the
 * check before either writes.
 */
final class OrderPlacement
{
    public function __construct(
        private readonly CartValidator $cart,
        private readonly LoyaltyLedger $loyalty,
        private readonly OrderStateMachine $orders,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function place(
        Customer $customer,
        Branch $branch,
        CustomerAddress $address,
        array $lines,
        string $idempotencyKey,
        int $loyaltyPointsToRedeem = 0,
        ?string $deliveryInstructions = null,
    ): Order {
        /*
         * An existing order for this key ends the request here.
         *
         * Returned rather than refused: the caller asked for something that
         * has already happened, and the honest answer is the order itself.
         */
        $existing = Order::where('customer_id', $customer->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $existing->load(['items.modifiers', 'branch.restaurant', 'address']);
        }

        // Priced from the database, not from anything the app sent.
        $validated = $this->cart->validate(
            $branch,
            $lines,
            (float) $address->lat,
            (float) $address->lng,
        );

        /*
         * Changes block placement.
         *
         * A price that moved or an item that sold out has to be seen and
         * accepted before the customer is charged. Placing anyway and telling
         * them afterwards is how an app loses someone's trust in one order.
         */
        if (! $validated['orderable']) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'changes' => $validated['changes'],
                'hint' => 'confirm_changes',
            ], 'Some items changed. Please review your order before confirming.');
        }

        return DB::transaction(function () use (
            $customer, $branch, $address, $validated, $idempotencyKey, $loyaltyPointsToRedeem, $deliveryInstructions
        ): Order {
            $discount = 0;

            /*
             * Points are spent inside the same transaction as the order.
             *
             * If order creation fails the spend rolls back with it, and if the
             * spend fails - not enough points, or a concurrent order took them -
             * no order is created. The two cannot come apart.
             */
            if ($loyaltyPointsToRedeem > 0) {
                $discount = min(
                    $this->loyalty->centimesFor($loyaltyPointsToRedeem),
                    $validated['subtotal_centimes'],
                );
            }

            $total = max(0, $validated['total_centimes'] - $discount);

            try {
                // A savepoint, for the same reason as the loyalty award: a
                // duplicate-key failure must not abort the transaction this
                // runs inside, or the recovery read below cannot run.
                $order = DB::transaction(fn (): Order => Order::create([
                    'branch_id' => $branch->id,
                    'customer_id' => $customer->id,
                    'customer_address_id' => $address->id,
                    'idempotency_key' => $idempotencyKey,
                    'status' => OrderStatus::Placed,
                    'subtotal_centimes' => $validated['subtotal_centimes'],
                    'delivery_fee_centimes' => $validated['delivery_fee_centimes'],
                    'loyalty_points_redeemed' => $loyaltyPointsToRedeem,
                    'discount_centimes' => $discount,
                    'total_centimes' => $total,
                    'allowed_vehicle_types' => ['moto', 'car'],
                    'placed_at' => now(),
                ]));
            } catch (QueryException $e) {
                /*
                 * Two taps arrived at once and the other won the insert.
                 *
                 * The index did its job; return the order that exists rather
                 * than failing a request that asked for something already true.
                 */
                if (($e->errorInfo[0] ?? null) === '23505') {
                    return Order::where('customer_id', $customer->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->firstOrFail()
                        ->load(['items.modifiers', 'branch.restaurant', 'address']);
                }

                throw $e;
            }

            foreach ($validated['lines'] as $line) {
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'menu_item_id' => $line['_model_id'],
                    // Copied at capture. Re-reading from the menu later would
                    // rewrite history every time an owner edits a price.
                    'name' => $line['name'],
                    'unit_price_centimes' => $line['unit_price_centimes'],
                    'quantity' => $line['quantity'],
                    'line_total_centimes' => $line['line_total_centimes'],
                    'notes' => $line['notes'],
                ]);

                foreach ($line['_modifier_models'] as $modifier) {
                    OrderItemModifier::create([
                        'order_item_id' => $orderItem->id,
                        'menu_item_modifier_id' => $modifier->id,
                        'name' => $modifier->name,
                        'price_delta_centimes' => $modifier->price_delta_centimes,
                    ]);
                }
            }

            if ($loyaltyPointsToRedeem > 0) {
                $this->loyalty->redeem($customer, $loyaltyPointsToRedeem, $order);
            }

            if ($deliveryInstructions !== null && $deliveryInstructions !== '') {
                $address->forceFill([
                    'instructions' => mb_substr($deliveryInstructions, 0, 500),
                ])->save();
            }

            return $order->load(['items.modifiers', 'branch.restaurant', 'address']);
        });
    }

    /**
     * Award points for an order the backend has confirmed delivered.
     *
     * Called from the delivery completion path, never from checkout: an order
     * that is cancelled after payment should not have earned anything, and
     * awarding at placement would mean clawing points back from someone who
     * did nothing wrong.
     */
    public function awardLoyaltyForDelivered(Order $order): void
    {
        if ($order->status !== OrderStatus::Delivered) {
            return;
        }

        $this->loyalty->earnForDelivered($order);
    }
}
