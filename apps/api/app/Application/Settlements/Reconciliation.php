<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Orders\OrderTips;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use App\Models\City;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ReconciliationMismatch;
use App\Models\ReconciliationReport;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The daily reconciliation (audit G-123).
 *
 * For one city and one local calendar day it compares three records that
 * should agree - the orders, the payments recorded against them (mobile money
 * or cash collected at the door), and the settlement statements - and lists
 * every order where they do not. Totals are kept per currency; nothing adds
 * francs to dollars. Running it again for the same day replaces that day's
 * report.
 *
 * Payments are records only: this finds disagreements for a person to look
 * at, it never moves money.
 */
final class Reconciliation
{
    public const CODES = [
        'not_paid',               // delivered with no payment and no cash recorded (door or counter)
        'payment_amount_differs', // the mobile-money amount is not the order total
        'payment_currency_differs',
        'cash_amount_differs',    // the cash collected is not the order total
        'paid_twice',             // both a mobile-money payment and cash
        'cancelled_but_paid',     // cancelled, paid, and no refund flagged
        'settled_amount_differs', // the statement's gross is not the order subtotal
        'missing_from_statement', // a statement covers its day but not the order
    ];

    public function run(City $city, CarbonImmutable $date): ReconciliationReport
    {
        $tz = (string) $city->getAttribute('timezone');
        $start = CarbonImmutable::parse($date->format('Y-m-d'), $tz)->startOfDay();
        $end = $start->addDay();

        $orders = Order::query()
            ->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->where('branches.city_id', $city->getKey())
            ->where(fn ($q) => $q
                ->where(fn ($d) => $d->where('orders.status', OrderStatus::Delivered->value)->where('orders.delivered_at', '>=', $start)->where('orders.delivered_at', '<', $end))
                ->orWhere(fn ($c) => $c->where('orders.status', OrderStatus::Cancelled->value)->where('orders.cancelled_at', '>=', $start)->where('orders.cancelled_at', '<', $end)))
            ->select('orders.*', 'branches.restaurant_id as recon_restaurant_id')
            // Counter cash reads them (Order::cashToCollect): one query.
            ->with('payments')
            ->get();

        $ids = $orders->pluck('id')->all();
        // The order's own payments. A tip paid after delivery is the driver's
        // money and is checked against the tip, not the order (tracker #54).
        $allPaid = Payment::whereIn('order_id', $ids)->where('status', PaymentStatus::Succeeded)->get();
        $payments = $allPaid->where('purpose', Payment::FOR_ORDER)->groupBy('order_id');
        $tipPayments = $allPaid->where('purpose', Payment::FOR_TIP)->groupBy('order_id');
        $lines = SettlementLine::whereIn('order_id', $ids)->where('kind', 'order')->get()->keyBy('order_id');

        $totals = [];
        $mismatches = [];
        $add = function (string $currency, string $key, int $amount) use (&$totals): void {
            $totals[$currency] ??= ['orders_delivered' => 0, 'delivered_total_minor' => 0, 'payments_recorded_minor' => 0, 'cash_collected_minor' => 0, 'settled_gross_minor' => 0];
            $totals[$currency][$key] += $amount;
        };
        $flag = function (Order $order, string $code, ?int $expected, ?int $actual) use (&$mismatches): void {
            $mismatches[] = ['order_id' => $order->id, 'code' => $code, 'currency' => $order->currency ?? 'CDF',
                'expected_minor' => $expected, 'actual_minor' => $actual];
        };

        foreach ($orders as $order) {
            $currency = (string) ($order->currency ?? 'CDF');
            $paid = $payments->get($order->id, collect());
            $paidAmount = (int) $paid->sum('amount_centimes');
            // Cash at the door, or at the counter for a pickup (review F1).
            // A pickup closed before the counter was recorded still counts.
            $cash = $order->cash_collected_centimes
                ?? ($order->status === OrderStatus::Delivered ? ($order->cashHeldByRestaurant() ?: null) : null);

            if ($order->status === OrderStatus::Cancelled) {
                if ($paid->isNotEmpty() && $paid->whereNull('refund_required_at')->isNotEmpty()) {
                    $flag($order, 'cancelled_but_paid', 0, $paidAmount);
                }

                continue;
            }

            // What the customer owed for the order: its total and a tip
            // chosen at checkout, paid together in cash or by mobile money.
            $due = OrderTips::amountDue($order);

            $add($currency, 'orders_delivered', 1);
            $add($currency, 'delivered_total_minor', (int) $order->total_centimes);
            $add($currency, 'payments_recorded_minor', $paidAmount);
            $add($currency, 'cash_collected_minor', (int) ($cash ?? 0));

            foreach ($paid as $payment) {
                if ($payment->currency !== $currency) {
                    $flag($order, 'payment_currency_differs', null, null);
                }
            }

            if ($paid->isNotEmpty() && $cash !== null) {
                $flag($order, 'paid_twice', $due, $paidAmount + (int) $cash);
            } elseif ($paid->isNotEmpty() && $paidAmount !== $due) {
                $flag($order, 'payment_amount_differs', $due, $paidAmount);
            } elseif ($paid->isEmpty() && $cash === null) {
                $flag($order, 'not_paid', $due, 0);
            } elseif ($paid->isEmpty() && (int) $cash !== $due) {
                $flag($order, 'cash_amount_differs', $due, (int) $cash);
            }

            // A tip added after delivery must match the tip payment taken.
            if ($order->getAttribute('tip_source') === OrderTips::AFTER_DELIVERY) {
                $tipPaid = (int) $tipPayments->get($order->id, collect())->sum('amount_centimes');
                if ($tipPaid !== (int) $order->getAttribute('tip_centimes')) {
                    $flag($order, 'payment_amount_differs', (int) $order->getAttribute('tip_centimes'), $tipPaid);
                }
            }

            $line = $lines->get($order->id);
            if ($line !== null) {
                $add($currency, 'settled_gross_minor', (int) $line->getAttribute('gross_minor'));
                if ((int) $line->getAttribute('gross_minor') !== (int) $order->subtotal_centimes) {
                    $flag($order, 'settled_amount_differs', (int) $order->subtotal_centimes, (int) $line->getAttribute('gross_minor'));
                }
            } else {
                $covered = SettlementStatement::where('party_type', 'restaurant')
                    ->where('restaurant_id', $order->getAttribute('recon_restaurant_id'))
                    ->where('currency', $currency)
                    ->where('period_start', '<=', $order->delivered_at)
                    ->where('period_end', '>', $order->delivered_at)
                    ->exists();
                if ($covered) {
                    $flag($order, 'missing_from_statement', (int) $order->subtotal_centimes, null);
                }
            }
        }

        ksort($totals);

        return DB::transaction(function () use ($city, $start, $orders, $totals, $mismatches): ReconciliationReport {
            $report = ReconciliationReport::firstOrNew([
                'city_id' => $city->getKey(),
                'business_date' => $start->format('Y-m-d'),
            ]);
            $report->fill([
                'totals' => $totals,
                'orders_checked' => $orders->count(),
                'mismatch_count' => count($mismatches),
                'generated_at' => now(),
            ])->save();

            ReconciliationMismatch::where('reconciliation_report_id', $report->getKey())->delete();
            foreach ($mismatches as $m) {
                ReconciliationMismatch::create($m + ['reconciliation_report_id' => $report->getKey(), 'created_at' => now()]);
            }

            return $report;
        });
    }
}
