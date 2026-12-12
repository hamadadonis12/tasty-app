<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * When a delivery should reach the customer, as a short window
 * ("11:45 - 12:00"), and whether it is still on time.
 *
 * Worked out from the delivery's own arrival estimate (dropoff_eta_at), the
 * same time the lock-screen card shows; the caller passes it in. Without an
 * estimate there is no window, and none is invented: the app then shows no
 * time at all.
 *
 * The window starts on a five-minute mark at or before the estimate minus
 * five minutes and lasts fifteen minutes, so it always contains the
 * estimate and every app shows the same two times. "late" means the end of
 * the window has passed and the order is still not delivered.
 *
 * A plain rule with no data of its own, so it lives with the shared order
 * words (Domain): the order card (Ordering) and the iPhone Live Activity
 * (Notifications) both use it and show the same two times.
 */
final class OrderArrival
{
    public const WINDOW_MINUTES = 15;

    /**
     * @return array{from: string, to: string, eta_at: string, status: 'on_time'|'late'}|null
     */
    public static function window(?CarbonInterface $eta, ?CarbonInterface $now = null): ?array
    {
        $bounds = self::bounds($eta, $now);

        if ($bounds === null || $eta === null) {
            return null;
        }

        return [
            'from' => $bounds['from']->toIso8601String(),
            'to' => $bounds['to']->toIso8601String(),
            'eta_at' => CarbonImmutable::instance($eta)->toIso8601String(),
            'status' => $bounds['late'] ? 'late' : 'on_time',
        ];
    }

    /**
     * The same window as times: its start, its end, and whether its end has
     * passed. Null without an estimate.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, late: bool}|null
     */
    public static function bounds(?CarbonInterface $eta, ?CarbonInterface $now = null): ?array
    {
        if ($eta === null) {
            return null;
        }

        $eta = CarbonImmutable::instance($eta);
        $start = $eta->subMinutes(5)->second(0);
        $from = $start->minute($start->minute - ($start->minute % 5));
        $to = $from->addMinutes(self::WINDOW_MINUTES);
        $now = CarbonImmutable::instance($now ?? now());

        return ['from' => $from, 'to' => $to, 'late' => $now->greaterThan($to)];
    }
}
