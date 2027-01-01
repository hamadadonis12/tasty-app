<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Driver;
use App\Models\DriverShift;
use App\Models\FleetPartner;
use App\Models\FleetShiftTarget;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Shifts for fleet partners' drivers (docs/fleet/README.md).
 *
 * A fleet books its drivers for hours, and says how many drivers it wants
 * on the road each hour of the week. The board compares the two, hour by
 * hour, so the gaps show before the evening rush rather than during it.
 *
 * When a fleet turns "require_shift" on, its drivers get orders only during
 * a booked shift (DriverEligibility::NO_SHIFT); otherwise shifts are a plan
 * and drivers may still work whenever they go online.
 *
 * Times are stored in UTC and shown in the fleet's city time. One driver's
 * shifts never overlap: bookings for one driver are serialised by a
 * transaction-scoped advisory lock and checked inside it.
 */
final class DriverShifts
{
    /** pg advisory lock namespace: "SHFT". */
    private const LOCK_NAMESPACE = 0x53484654;

    public const LONGEST_HOURS = 12;

    public const DAYS_AHEAD = 28;

    public function __construct(private readonly AuditLogger $audit) {}

    public function book(FleetPartner $fleet, Driver $driver, CarbonImmutable $startsAt, CarbonImmutable $endsAt, User $actor): DriverShift
    {
        $startsAt = $startsAt->utc()->startOfMinute();
        $endsAt = $endsAt->utc()->startOfMinute();

        $errors = match (true) {
            $endsAt->lte($startsAt) => ['ends_at' => [__('The shift must end after it starts.')]],
            $startsAt->diffInMinutes($endsAt) > self::LONGEST_HOURS * 60 => ['ends_at' => [__('A shift lasts at most :hours hours.', ['hours' => self::LONGEST_HOURS])]],
            $endsAt->lte(now()) => ['starts_at' => [__('This time has already passed.')]],
            $startsAt->gt(now()->addDays(self::DAYS_AHEAD)) => ['starts_at' => [__('Shifts can be booked up to :days days ahead.', ['days' => self::DAYS_AHEAD])]],
            default => null,
        };

        if ($errors !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, $errors);
        }

        return DB::transaction(function () use ($fleet, $driver, $startsAt, $endsAt, $actor): DriverShift {
            DB::select('select pg_advisory_xact_lock(?, ?)', [self::LOCK_NAMESPACE, (int) $driver->id]);

            $overlaps = DriverShift::query()->where('driver_id', $driver->id)->where('status', 'booked')
                ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)->exists();

            if ($overlaps) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'starts_at' => [__('This driver already has a shift at that time.')],
                ]);
            }

            $shift = DriverShift::create([
                'driver_id' => $driver->id,
                'fleet_partner_id' => $fleet->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'created_by' => $actor->id,
            ]);

            $this->audit->record('fleet.shift.booked', $shift, $actor, after: [
                'driver_id' => $driver->public_id,
                'starts_at' => $startsAt->toIso8601String(),
                'ends_at' => $endsAt->toIso8601String(),
            ]);

            return $shift;
        });
    }

    public function cancel(DriverShift $shift, User $actor): DriverShift
    {
        if ($shift->getAttribute('status') !== 'booked' || $shift->ends_at->lte(now())) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['shift' => [__('Only a booked shift that has not ended can be cancelled.')]]);
        }

        $shift->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id])->save();
        $this->audit->record('fleet.shift.cancelled', $shift, $actor);

        return $shift;
    }

    /**
     * Replace the drivers the fleet wants on the road for the given days.
     *
     * @param  array<int, list<int>>  $byWeekday  ISO weekday => 24 numbers, one per hour
     */
    public function setTargets(FleetPartner $fleet, array $byWeekday, User $actor): void
    {
        DB::transaction(function () use ($fleet, $byWeekday, $actor): void {
            foreach ($byWeekday as $weekday => $hours) {
                FleetShiftTarget::query()->where('fleet_partner_id', $fleet->id)->where('weekday', $weekday)->delete();

                $rows = [];
                foreach ($hours as $hour => $needed) {
                    if ((int) $needed > 0) {
                        $rows[] = [
                            'fleet_partner_id' => $fleet->id,
                            'weekday' => $weekday,
                            'hour' => $hour,
                            'drivers_needed' => (int) $needed,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }
                }
                if ($rows !== []) {
                    FleetShiftTarget::insert($rows);
                }
            }

            $this->audit->record('fleet.shift_targets.updated', $fleet, $actor, after: ['weekdays' => array_keys($byWeekday)]);
        });
    }

    /**
     * Whether a fleet partner's driver may take orders now: always, unless
     * their fleet requires booked shifts, then only during one.
     */
    public function mayWorkNow(Driver $driver): bool
    {
        $fleet = $driver->company();

        if ($fleet === null || ! $fleet->require_shift) {
            return true;
        }

        return DriverShift::query()->where('driver_id', $driver->id)->where('status', 'booked')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->exists();
    }

    /**
     * One day of the fleet's shifts, in its city time: per hour how many
     * drivers it wants and how many are booked, and each driver's shifts.
     *
     * @return array{
     *     date: string, timezone: string, now_hour: ?float,
     *     hours: list<array{hour: int, needed: int, booked: int, short: int}>,
     *     targets: array<int, list<int>>,
     *     rows: list<array{driver_id: string, name: ?string, shifts: list<array{id: string, starts_at: string, ends_at: string, from: float, to: float, cancellable: bool}>}>
     * }
     */
    public function board(FleetPartner $fleet, string $date): array
    {
        $tz = (string) ($fleet->city?->getAttribute('timezone') ?? config('app.timezone'));
        $day = CarbonImmutable::parse($date, $tz)->startOfDay();
        $end = $day->addDay();
        $now = CarbonImmutable::now($tz);

        $shifts = DriverShift::query()->where('fleet_partner_id', $fleet->id)->where('status', 'booked')
            ->where('starts_at', '<', $end->utc())->where('ends_at', '>', $day->utc())
            ->with('driver.user:id,name')->orderBy('starts_at')->get();

        $targets = FleetShiftTarget::query()->where('fleet_partner_id', $fleet->id)->get();
        $byWeekday = [];
        for ($w = 1; $w <= 7; $w++) {
            $byWeekday[$w] = array_fill(0, 24, 0);
        }
        foreach ($targets as $t) {
            $byWeekday[$t->weekday][$t->hour] = $t->drivers_needed;
        }

        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $from = $day->addHours($h);
            $to = $from->addHour();
            $booked = $shifts->filter(fn (DriverShift $s): bool => $s->starts_at->lt($to) && $s->ends_at->gt($from))
                ->pluck('driver_id')->unique()->count();
            $needed = $byWeekday[$day->isoWeekday()][$h];
            $hours[] = ['hour' => $h, 'needed' => $needed, 'booked' => $booked, 'short' => max(0, $needed - $booked)];
        }

        $rows = $shifts->groupBy('driver_id')->map(fn ($group): array => [
            'driver_id' => (string) $group->first()->driver?->public_id,
            'name' => $group->first()->driver?->user?->name,
            'shifts' => $group->map(fn (DriverShift $s): array => [
                'id' => (string) $s->public_id,
                'starts_at' => $s->starts_at->toIso8601String(),
                'ends_at' => $s->ends_at->toIso8601String(),
                'from' => $this->hourOf($s->starts_at, $day, $tz),
                'to' => $this->hourOf($s->ends_at, $day, $tz),
                'cancellable' => $s->ends_at->gt(now()),
            ])->values()->all(),
        ])->sortBy('name')->values()->all();

        return [
            'date' => $day->toDateString(),
            'timezone' => $tz,
            'now_hour' => $now->isSameDay($day) ? round($now->hour + $now->minute / 60, 2) : null,
            'hours' => $hours,
            'targets' => $byWeekday,
            'rows' => $rows,
        ];
    }

    /**
     * A driver's own shifts, for the driver app: the one going on now and
     * those of the next seven days, in the fleet's city time. Null fleet for
     * a TastyLife driver, who has no shifts.
     *
     * @return array{
     *     fleet: ?string, required: bool, timezone: string, on_shift: bool,
     *     shifts: list<array{id: string, starts_at: string, ends_at: string}>
     * }
     */
    public function forDriver(Driver $driver): array
    {
        $fleet = $driver->company();
        $tz = (string) ($fleet?->city?->getAttribute('timezone') ?? config('app.timezone'));

        if ($fleet === null) {
            return ['fleet' => null, 'required' => false, 'timezone' => $tz, 'on_shift' => false, 'shifts' => []];
        }

        $shifts = DriverShift::query()->where('driver_id', $driver->id)->where('status', 'booked')
            ->where('ends_at', '>', now())->where('starts_at', '<', now()->addDays(7))
            ->orderBy('starts_at')->limit(50)->get();

        // A TastyLife driver sees the shifts part of the app only once
        // TastyLife Logistics books them a shift or requires shifts.
        if ($fleet->isTastyLife() && ! $fleet->require_shift && $shifts->isEmpty()) {
            return ['fleet' => null, 'required' => false, 'timezone' => $tz, 'on_shift' => false, 'shifts' => []];
        }

        return [
            'fleet' => (string) $fleet->getAttribute('name'),
            'required' => (bool) $fleet->require_shift,
            'timezone' => $tz,
            'on_shift' => $shifts->contains(fn (DriverShift $s): bool => $s->starts_at->lte(now())),
            'shifts' => $shifts->map(fn (DriverShift $s): array => [
                'id' => (string) $s->public_id,
                'starts_at' => $s->starts_at->toIso8601String(),
                'ends_at' => $s->ends_at->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** The hour of the day (0 to 24, with fractions) a moment falls at, clipped to the day. */
    private function hourOf(\DateTimeInterface $at, CarbonImmutable $day, string $tz): float
    {
        $local = CarbonImmutable::instance($at)->setTimezone($tz);

        if ($local->lt($day)) {
            return 0.0;
        }
        if ($local->gte($day->addDay())) {
            return 24.0;
        }

        return round($local->hour + $local->minute / 60, 2);
    }
}
