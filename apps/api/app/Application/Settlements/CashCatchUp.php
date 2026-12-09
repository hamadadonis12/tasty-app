<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Orders\OrderTips;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use App\Models\DriverCashEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SettlementAdjustment;
use App\Models\SettlementLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One-off catch-up for money from before the cash fixes were deployed
 * (review F1, F4; docs/ops/runbooks.md "Cash from before the cash fixes").
 * Both are safe to run twice: nothing already recorded is recorded again.
 */
final class CashCatchUp
{
    /**
     * Put cash drivers collected at the door since $since on their ledger.
     * Only from a moment operations chose (the last time drivers' cash was
     * fully settled by hand): earlier cash would be counted twice.
     *
     * @return array{orders: int, amount_minor: int}
     */
    public function backfillDriverCash(CarbonImmutable $since, bool $dryRun): array
    {
        $orders = Order::query()
            ->where('cash_collected_by', 'driver')
            ->whereNotNull('cash_collected_by_driver_id')
            ->where('cash_collected_at', '>=', $since)
            ->where('cash_collected_centimes', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('driver_cash_entries')->whereColumn('driver_cash_entries.order_id', 'orders.id')->where('driver_cash_entries.kind', 'collected'))
            ->orderBy('id')
            ->get()
            // The ledger holds what the driver keeps for TastyLife: the order
            // total, never the tip chosen at checkout, which was collected
            // with it but is the driver's (as HandoverService records it).
            // An order whose points covered the total owes TastyLife nothing.
            ->filter(fn (Order $order): bool => self::heldForTastyLife($order) > 0)
            ->values();

        if (! $dryRun) {
            DB::transaction(function () use ($orders): void {
                foreach ($orders as $order) {
                    DriverCashEntry::create([
                        'driver_id' => $order->getAttribute('cash_collected_by_driver_id'),
                        'kind' => 'collected',
                        'amount_minor' => self::heldForTastyLife($order),
                        'currency' => (string) ($order->getAttribute('currency') ?? 'CDF'),
                        'order_id' => $order->id,
                        'note' => 'backfill',
                        'occurred_at' => $order->getAttribute('cash_collected_at'),
                        'created_at' => now(),
                    ]);
                }
            });
        }

        return ['orders' => $orders->count(), 'amount_minor' => (int) $orders->sum(fn (Order $order): int => self::heldForTastyLife($order))];
    }

    /** What the driver took at the door, less the checkout tip that is theirs. */
    private static function heldForTastyLife(Order $order): int
    {
        $tip = $order->getAttribute('tip_source') === OrderTips::CHECKOUT ? (int) $order->getAttribute('tip_centimes') : 0;

        return max(0, (int) $order->getAttribute('cash_collected_centimes') - $tip);
    }

    /**
     * Cash pickups that went on a statement before the counter cash was set
     * against it: the restaurant was paid the food it had already been paid
     * for at the counter. Each gets a correction adjustment of minus that
     * cash, taken off the restaurant's next statement.
     *
     * @return array{orders: int, amount_minor: int}
     */
    public function correctCashPickups(bool $dryRun): array
    {
        $lines = SettlementLine::query()
            ->where('kind', 'order')
            ->where('cash_held_minor', 0)
            ->whereHas('order', fn ($q) => $q->where('fulfilment', 'pickup')->where('status', OrderStatus::Delivered->value))
            ->whereNotExists(fn ($q) => $q->from('settlement_adjustments')->whereColumn('settlement_adjustments.order_id', 'settlement_lines.order_id')->where('settlement_adjustments.reason_code', 'cash_pickup_correction'))
            ->with(['order.payments', 'order.branch', 'statement'])
            ->orderBy('id')
            ->get();

        $count = 0;
        $amount = 0;

        DB::transaction(function () use ($lines, $dryRun, &$count, &$amount): void {
            foreach ($lines as $line) {
                $order = $line->getRelationValue('order');
                $statement = $line->getRelationValue('statement');
                $held = $order instanceof Order ? $order->cashHeldByRestaurant() : 0;

                // Paid online, even if the payment was later flagged for a
                // refund (a dispute): no cash changed hands at the counter.
                // Every order from before the way to pay was recorded reads
                // as "cash", so the payments decide, not the order's method.
                if ($order instanceof Order && self::wasPaidOnline($order)) {
                    continue;
                }

                if ($held <= 0 || $statement === null) {
                    continue;
                }

                $count++;
                $amount += $held;

                if ($dryRun) {
                    continue;
                }

                SettlementAdjustment::create([
                    'party_type' => 'restaurant',
                    'restaurant_id' => $statement->getAttribute('restaurant_id'),
                    'currency' => $statement->getAttribute('currency'),
                    'amount_minor' => -$held,
                    'reason_code' => 'cash_pickup_correction',
                    'order_id' => $order->id,
                    'note' => sprintf('Cash taken at the counter for %s, paid out on %s', $order->reference, $statement->getAttribute('number')),
                ]);
            }
        });

        return ['orders' => $count, 'amount_minor' => $amount];
    }

    private static function wasPaidOnline(Order $order): bool
    {
        return $order->getRelation('payments')->contains(
            fn (Payment $p): bool => $p->getAttribute('purpose') === Payment::FOR_ORDER
                && in_array($p->status, [PaymentStatus::Succeeded, PaymentStatus::Refunded], true),
        );
    }
}
