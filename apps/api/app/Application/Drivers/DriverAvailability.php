<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Models\Driver;

/**
 * Whether a driver is on the road and where they stand in the waiting queue
 * (tracker G-97).
 *
 * Two columns on the drivers row: `availability` (online or offline) and
 * `idle_since` (when they last became free; dispatch offers the next order
 * to whoever has waited longest, audit G-175). Dispatch, deliveries and
 * handover used to write them directly; they now ask here, so the Drivers
 * module is the only one that writes its own table.
 *
 * Each method writes inside the caller's transaction, the same row the
 * caller already read or locked, so lock order and timing are unchanged.
 */
final class DriverAvailability
{
    /** Free for the next order, at the back of the queue from now. */
    public function freeFromNow(?Driver $driver): void
    {
        $driver?->forceFill(['idle_since' => now()])->save();
    }

    /**
     * Free again, keeping their place in the queue if they already had one:
     * a driver who declines or lets an offer lapse is not sent to the back
     * (audit G-175).
     */
    public function freeKeepingPlace(Driver $driver): void
    {
        if ($driver->getAttribute('idle_since') === null) {
            $driver->forceFill(['idle_since' => now()])->save();
        }
    }

    /**
     * Several drivers freed at once, from now: the ones still being asked
     * about an order that was just cancelled.
     *
     * @param  iterable<int>  $driverIds
     */
    public function freeAllFromNow(iterable $driverIds): void
    {
        $ids = collect($driverIds)->map(fn ($id): int => (int) $id)->all();

        if ($ids !== []) {
            Driver::whereIn('id', $ids)->update(['idle_since' => now()]);
        }
    }

    /** Working on a delivery: out of the waiting queue. */
    public function busy(Driver $driver): void
    {
        $driver->forceFill(['idle_since' => null])->save();
    }

    /** Off the road: offline and out of the queue. */
    public function takeOffline(Driver $driver): void
    {
        $driver->forceFill(['availability' => 'offline', 'idle_since' => null])->save();
        app(OnlineSessions::class)->close((int) $driver->getKey(), OnlineSessions::TAKEN_OFFLINE);
    }
}
