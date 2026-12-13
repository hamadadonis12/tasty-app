<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Models\Delivery;
use App\Models\DispatchOffer;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

final class OfferResource
{
    public static function make(DispatchOffer $offer): array
    {
        $delivery = $offer->delivery;
        $order = $delivery->order;
        $branch = $order->branch;

        return [
            'id' => $offer->public_id,
            'status' => $offer->status,

            /*
             * The absolute deadline, and a convenience remainder.
             *
             * expires_at is authoritative; seconds_remaining is only what the
             * server saw at the moment it answered. The app renders a
             * countdown from expires_at and has no way to move it - a duration
             * alone would let a paused app or a skewed phone clock quietly
             * extend the offer.
             */
            'expires_at' => $offer->expires_at->toIso8601String(),
            'seconds_remaining' => $offer->secondsRemaining(),

            'payout_centimes' => $delivery->payout_centimes,
            // What the payout is in: the order's currency (audit NF-050).
            'payout_currency' => (string) ($delivery->getAttribute('payout_currency') ?? 'CDF'),
            // The busy-time part of the payout, already included above (tracker G-124).
            'busy_bonus_centimes' => (int) ($delivery->getAttribute('busy_bonus_centimes') ?? 0),

            /*
             * The customer's tip, all of it the driver's (staging report D5),
             * so the driver sees the whole pay before accepting: fee + tip.
             * In the order's currency, which tip_currency names; the app adds
             * the two only when they are in the same money.
             */
            'tip_centimes' => (int) ($order->getAttribute('tip_centimes') ?? 0),
            'tip_currency' => (string) ($order->getAttribute('currency') ?? 'CDF'),

            'pickup' => [
                'restaurant' => $branch->restaurant->name,
                'branch' => $branch->name,
                'address' => $branch->address,
                'lat' => $branch->lat,
                'lng' => $branch->lng,
                /*
                 * When the food is ready (staging report D4). Dispatch starts
                 * at Ready, so this is normally already true, and the offer
                 * said "Kitchen needs about 20 min" from the branch's usual
                 * preparation time. food_ready and ready_at say how it really
                 * is; preparation_minutes is now the minutes still to wait,
                 * and null once the food is ready, so an older app shows no
                 * kitchen line at all rather than a wrong one.
                 */
                'food_ready' => self::foodReady($order),
                'ready_at' => self::readyAt($order)?->toIso8601String(),
                'preparation_minutes' => self::minutesUntilReady($order),
            ],

            /*
             * Approximate until the driver accepts.
             *
             * A pending offer gives the area and the distance so a driver can
             * judge the job, and withholds the exact address, the customer's
             * name and their phone number. Sending them with the offer would
             * hand a customer's details to every driver who was merely asked -
             * including everyone who declined.
             */
            'dropoff' => [
                'area' => $order->dropoffArea(),
                'grid_distance' => $delivery->dropoff_grid_distance,
                'eta_at' => $delivery->dropoff_eta_at?->toIso8601String(),
            ],

            'order' => [
                'reference' => $order->reference,
                'item_count' => $order->items()->sum('quantity'),
            ],

            /*
             * A second order for a driver already on their way (grouped
             * deliveries, tracker G-124): which of their orders it joins and
             * how much longer that customer waits. Null for an ordinary offer.
             */
            'grouped_with' => self::groupedWith($offer),
        ];
    }

    private static function foodReady(Model $order): bool
    {
        return $order->getAttribute('ready_at') !== null;
    }

    /** When it was ready, or when the kitchen says it will be. */
    private static function readyAt(Model $order): ?CarbonInterface
    {
        $at = $order->getAttribute('ready_at') ?? $order->getAttribute('estimated_ready_at');

        return $at instanceof CarbonInterface ? $at : null;
    }

    private static function minutesUntilReady(Model $order): ?int
    {
        if (self::foodReady($order)) {
            return null;
        }

        $at = self::readyAt($order);

        return $at === null ? null : max(1, (int) ceil(now()->diffInSeconds($at, false) / 60));
    }

    /** @return array{delivery_id: string, order_reference: ?string, extra_minutes: ?int}|null */
    private static function groupedWith(DispatchOffer $offer): ?array
    {
        $host = $offer->getAttribute('grouped_with_delivery_id') === null ? null : $offer->getRelationValue('groupedWith');

        if (! $host instanceof Delivery) {
            return null;
        }

        return [
            'delivery_id' => (string) $host->getAttribute('public_id'),
            'order_reference' => $host->orderReference(),
            'extra_minutes' => $offer->getAttribute('group_extra_minutes'),
        ];
    }
}
