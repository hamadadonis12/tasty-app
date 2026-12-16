<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Realtime\EventBus;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\TipConfirmed;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Tips for drivers, from the order's side (tracker #54).
 *
 * A tip is the driver's, all of it. It is kept on the order apart from
 * total_centimes, so restaurant revenue, commission, settlement statements
 * and reports - which all read the order total or the food subtotal - never
 * include it.
 *
 * Two ways to give one:
 *
 * - at checkout ("checkout"): paid with the order. In cash, the driver
 *   collects the total plus the tip at the door; by mobile money, the tip is
 *   part of the one payment. It becomes the driver's when the order is
 *   delivered; a cancelled order pays no tip and a prepaid one is refunded
 *   whole, tip included.
 * - after delivery ("after_delivery"), within a day: the driver has gone,
 *   so it is paid by mobile money as a payment of its own (purpose "tip").
 *   It is written on the order, and becomes the driver's, when that payment
 *   is confirmed.
 *
 * One tip per order. Amounts are capped per currency (config/orders.php).
 */
final class OrderTips
{
    public const CHECKOUT = 'checkout';

    public const AFTER_DELIVERY = 'after_delivery';

    public function __construct(private readonly EventBus $events) {}

    public static function enabled(): bool
    {
        return (bool) config('orders.tips.enabled', true);
    }

    /**
     * What the apps offer for an order in this currency.
     *
     * @return array{enabled: bool, currency: string, presets: list<int>, max_centimes: int}
     */
    public static function options(string $currency): array
    {
        $rule = (array) config("orders.tips.currencies.{$currency}", []);
        $max = (int) ($rule['max_minor'] ?? 0);

        return [
            'enabled' => self::enabled() && $max > 0,
            'currency' => $currency,
            'presets' => array_values(array_filter(
                array_map('intval', (array) ($rule['presets'] ?? [])),
                fn (int $p): bool => $p > 0 && $p <= $max,
            )),
            'max_centimes' => $max,
        ];
    }

    /** A tip chosen at checkout, refused before anything is written. */
    public function assertCheckoutTip(string $currency, int $amount, bool $pickup): void
    {
        if ($amount === 0) {
            return;
        }

        // A pickup order has no driver to tip.
        if ($pickup) {
            throw DomainException::of(ErrorCode::TipNotAllowed, ['reason' => 'pickup'], __('A pickup order has no driver to tip.'));
        }

        $this->assertAmount($currency, $amount);
    }

    /**
     * Whether this order can be tipped now, after its delivery.
     */
    public function assertCanTipAfterDelivery(Order $order, int $amount): void
    {
        if ($order->status !== OrderStatus::Delivered || $order->isPickup()) {
            throw DomainException::of(ErrorCode::TipNotAllowed, ['reason' => 'not_delivered'], __('A tip can be added once your order has been delivered.'));
        }

        if ((int) $order->getAttribute('tip_centimes') > 0) {
            throw DomainException::of(ErrorCode::TipNotAllowed, ['reason' => 'already_tipped'], __('You already tipped the driver for this order.'));
        }

        $until = self::canTipUntil($order);

        if ($until === null || $until->isPast()) {
            throw DomainException::of(ErrorCode::TipNotAllowed, ['reason' => 'too_late'], __('A tip can be added up to a day after delivery.'));
        }

        $this->assertAmount((string) ($order->currency ?? 'CDF'), $amount);
    }

    /** Until when a delivered order may still be tipped, or null if never. */
    public static function canTipUntil(Order $order): ?CarbonInterface
    {
        $delivered = $order->getAttribute('delivered_at');

        if (! self::enabled() || $delivered === null || $order->isPickup() || (int) $order->getAttribute('tip_centimes') > 0) {
            return null;
        }

        return $delivered->copy()->addHours(max(1, (int) config('orders.tips.after_delivery_hours', 24)));
    }

    /**
     * What the customer pays for the order itself: the total, and a tip
     * chosen at checkout. A tip added after delivery is paid separately.
     */
    public static function amountDue(Order $order): int
    {
        $tip = $order->getAttribute('tip_source') === self::CHECKOUT ? (int) $order->getAttribute('tip_centimes') : 0;

        return (int) $order->total_centimes + $tip;
    }

    /**
     * What is left to pay by mobile money or cash: the amount due less the
     * part paid from the wallet at checkout (docs/ops/wallet.md).
     */
    public static function leftToPay(Order $order): int
    {
        return max(0, self::amountDue($order) - (int) ($order->getAttribute('wallet_paid_centimes') ?? 0));
    }

    /**
     * The provider confirmed a tip paid after delivery. Written once: a
     * second confirmation finds the tip already there and changes nothing.
     */
    public function paidAfterDelivery(Order $order, int $amount): void
    {
        DB::transaction(function () use ($order, $amount): void {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $locked->getAttribute('tip_centimes') > 0 || $amount <= 0) {
                return;
            }

            $locked->forceFill([
                'tip_centimes' => $amount,
                'tip_source' => self::AFTER_DELIVERY,
                'tip_added_at' => now(),
            ])->save();

            // The driver's earnings are Fulfilment's: told by event, after
            // the commit (App\Listeners\RecordTipForDriver).
            TipConfirmed::dispatch((int) $locked->getKey());

            $this->events->orderUpdated($locked, 'tip_added');
        });
    }

    private function assertAmount(string $currency, int $amount): void
    {
        $options = self::options($currency);

        if (! $options['enabled']) {
            throw DomainException::of(ErrorCode::TipNotAllowed, ['reason' => 'tips_off'], __('Tips are not available for this order.'));
        }

        if ($amount < 1 || $amount > $options['max_centimes']) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'tip_centimes' => [__('A tip can be at most :amount.', ['amount' => number_format(intdiv($options['max_centimes'], 100)).' '.$currency])],
                'max_centimes' => $options['max_centimes'],
            ]);
        }
    }
}
