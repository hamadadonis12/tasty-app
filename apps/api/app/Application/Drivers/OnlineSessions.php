<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * When each driver was online (enterprise gaps B2), for "online time today"
 * on the driver's home screen.
 *
 * One row in driver_online_sessions per stretch online: opened when the
 * driver goes online, closed when they go offline, sign out on their last
 * phone, are taken off the road (an expired document, a KYC decision), or
 * their app goes silent (drivers:offline-when-silent, which closes it at the
 * last sign of life rather than when the job noticed). A driver has at most
 * one open row; opening again while one is open keeps the first.
 */
final class OnlineSessions
{
    public const WENT_OFFLINE = 'went_offline';

    public const SIGNED_OUT = 'signed_out';

    public const SILENT = 'silent';

    public const TAKEN_OFFLINE = 'taken_offline';

    public function open(int $driverId, ?CarbonInterface $at = null): void
    {
        $at ??= now();

        if (DB::table('driver_online_sessions')->where('driver_id', $driverId)->whereNull('ended_at')->exists()) {
            return;
        }

        try {
            // A savepoint of its own: two "go online" taps at once meet the
            // one-open-row index, and the second simply finds the first.
            DB::transaction(fn () => DB::table('driver_online_sessions')->insert([
                'driver_id' => $driverId,
                'started_at' => $at,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Already open.
        }
    }

    /**
     * Close the driver's open row, if any. $at is never before it started.
     */
    public function close(int $driverId, string $reason, ?CarbonInterface $at = null): void
    {
        $this->closeMany([$driverId], $reason, $at);
    }

    /**
     * @param  iterable<int>  $driverIds
     */
    public function closeMany(iterable $driverIds, string $reason, ?CarbonInterface $at = null): void
    {
        $ids = collect($driverIds)->map(fn ($id): int => (int) $id)->unique()->values()->all();

        if ($ids === []) {
            return;
        }

        $at ??= now();

        DB::table('driver_online_sessions')
            ->whereIn('driver_id', $ids)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => DB::raw('greatest(started_at, '.DB::getPdo()->quote($at->toIso8601String()).'::timestamptz)'),
                'end_reason' => $reason,
                'updated_at' => now(),
            ]);
    }

    /**
     * Rows left open for drivers who are no longer online: a path that took
     * them offline without coming here. Closed at their last online moment
     * known, or now. Returns how many were closed.
     */
    public function closeOrphans(): int
    {
        return DB::update(<<<'SQL'
            update driver_online_sessions s
            set ended_at = greatest(s.started_at, least(now(), coalesce(l.recorded_at, now()))),
                end_reason = ?,
                updated_at = now()
            from drivers d
            left join driver_locations l on l.id = d.current_location_id
            where s.driver_id = d.id and s.ended_at is null and d.availability <> 'online'
            SQL, [self::SILENT]);
    }

    /**
     * Seconds the driver was online between $from and $to (now by default),
     * counting an open row up to $to.
     */
    public function secondsBetween(int $driverId, CarbonInterface $from, ?CarbonInterface $to = null): int
    {
        $to = CarbonImmutable::instance($to ?? now());
        $from = CarbonImmutable::instance($from);

        if ($to->lte($from)) {
            return 0;
        }

        $row = DB::selectOne(<<<'SQL'
            select coalesce(sum(extract(epoch from (least(coalesce(ended_at, ?::timestamptz), ?::timestamptz) - greatest(started_at, ?::timestamptz)))), 0) as seconds
            from driver_online_sessions
            where driver_id = ?
              and started_at < ?::timestamptz
              and (ended_at is null or ended_at > ?::timestamptz)
            SQL, [
            $to->toIso8601String(), $to->toIso8601String(), $from->toIso8601String(),
            $driverId,
            $to->toIso8601String(), $from->toIso8601String(),
        ]);

        return max(0, (int) round((float) ($row->seconds ?? 0)));
    }
}
