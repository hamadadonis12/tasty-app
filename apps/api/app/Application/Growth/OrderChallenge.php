<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Domain\Growth\DeliveredOrders;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The monthly order challenge (HungerStation comparison: "Place your 18th
 * order and get 500 points"): bonus points when a customer's delivered
 * orders this month reach a milestone the administrators set in the points
 * rules ("5 orders: 200 points, 10 orders: 500 points"). Counted by calendar
 * month in Kinshasa; starts again each month. Off by default.
 *
 * The bonus is a 'bonus' ledger line tied to the order that reached the
 * milestone, at most one per order (unique index).
 */
final class OrderChallenge
{
    private const TIMEZONE = 'Africa/Kinshasa';

    public const NOTE_PREFIX = 'challenge:';

    public function __construct(
        private readonly LoyaltyProgramme $programme,
        private readonly DeliveredOrders $orders,
    ) {}

    /**
     * Where the customer stands this month, for the app's Points page.
     *
     * @return array{enabled: bool, month: string, ends_at: string, delivered: int, milestones: list<array{orders: int, points: int, reached: bool}>, next: ?array{orders: int, points: int, orders_left: int}}
     */
    public function progressFor(Customer $customer, ?CarbonImmutable $now = null): array
    {
        $rules = $this->programme->rules();
        [$from, $to] = $this->month($now);
        $milestones = $rules['challenge']['milestones'];
        $enabled = $rules['enabled'] && $rules['challenge']['enabled'] && $milestones !== [];
        $delivered = $enabled ? $this->orders->countFor((int) $customer->id, $from, $to) : 0;

        $next = null;
        $shown = [];
        foreach ($milestones as $m) {
            $shown[] = ['orders' => $m['orders'], 'points' => $m['points'], 'reached' => $delivered >= $m['orders']];
            if ($next === null && $delivered < $m['orders']) {
                $next = ['orders' => $m['orders'], 'points' => $m['points'], 'orders_left' => $m['orders'] - $delivered];
            }
        }

        return [
            'enabled' => $enabled,
            'month' => $from->setTimezone(self::TIMEZONE)->format('Y-m'),
            'ends_at' => $to->toIso8601String(),
            'delivered' => $delivered,
            'milestones' => $enabled ? $shown : [],
            'next' => $enabled ? $next : null,
        ];
    }

    /**
     * Give the bonus when this delivered order is the one that reaches a
     * milestone. Called only for delivered orders. Safe to call again for the
     * same order: nothing is given twice.
     */
    public function awardFor(int $orderId, int $customerId, DateTimeInterface $deliveredAt): ?LoyaltyEntry
    {
        $rules = $this->programme->rules();
        if (! $rules['enabled'] || ! $rules['challenge']['enabled']) {
            return null;
        }

        [$from, $to] = $this->month(CarbonImmutable::instance($deliveredAt));
        $count = $this->orders->countFor($customerId, $from, $to);

        foreach ($rules['challenge']['milestones'] as $m) {
            if ($m['orders'] !== $count) {
                continue;
            }

            try {
                // A savepoint of its own: this runs inside the delivery
                // completion, which a refused insert must not abort.
                return DB::transaction(fn (): LoyaltyEntry => LoyaltyEntry::create([
                    'customer_id' => $customerId,
                    'reason' => 'bonus',
                    'points' => $m['points'],
                    'order_id' => $orderId,
                    'note' => self::NOTE_PREFIX.$m['orders'],
                    'occurred_at' => now(),
                ]));
            } catch (QueryException $e) {
                if (($e->errorInfo[0] ?? null) === '23505') {
                    return null;
                }

                throw $e;
            }
        }

        return null;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the month in Kinshasa, as UTC instants */
    private function month(?CarbonImmutable $at = null): array
    {
        $local = ($at ?? CarbonImmutable::now())->setTimezone(self::TIMEZONE);
        $from = $local->startOfMonth();

        return [$from->utc(), $from->addMonth()->utc()];
    }
}
