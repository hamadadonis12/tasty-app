<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Driver;
use App\Models\DriverShift;
use App\Models\DriverShiftRequest;
use App\Models\FleetPartner;
use App\Models\FleetShiftTarget;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The delivery company's week of shifts (logistics portal redesign, Dec 2026).
 *
 * - week(): per day and slot (lunch, dinner, late), how many drivers were
 *   asked for and how many are planned; for slots already over, how many
 *   checked in. Plus who works this week and the requests waiting.
 * - copyWeek(): the shifts of the week before, booked again seven days on.
 * - checkIn(): when a driver goes online for a shift, the time is kept.
 * - ask() / decide(): a driver asks in the app to swap a shift or for a day
 *   off; the company approves or declines in the portal, and the driver is
 *   told in the app.
 */
final class FleetShiftPlanner
{
    /** The slots of the board: [key, first hour, hours long]. The late one runs past midnight. */
    public const SLOTS = [['lunch', 11, 4], ['dinner', 18, 5], ['late', 23, 3]];

    /** A driver may check in this many minutes before the shift starts. */
    public const CHECK_IN_EARLY_MINUTES = 15;

    public function __construct(
        private readonly DriverShifts $shifts,
        private readonly AuditLogger $audit,
    ) {}

    public static function lateCheckInMinutes(): int
    {
        return (int) config('fleet.late_check_in_minutes', 10);
    }

    /** @return array<string, mixed> */
    public function week(FleetPartner $fleet, ?string $start = null): array
    {
        $tz = $this->timezone($fleet);
        $now = CarbonImmutable::now($tz);
        $monday = ($start === null ? $now : CarbonImmutable::parse($start, $tz))->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
        $end = $monday->addDays(8);

        $shifts = DriverShift::query()->where('fleet_partner_id', $fleet->id)->where('status', 'booked')
            ->where('starts_at', '<', $end->utc())->where('ends_at', '>', $monday->utc())
            ->with('driver.user:id,name')->orderBy('starts_at')->get();

        $targets = $this->targets($fleet);
        $days = [];
        for ($d = 0; $d < 7; $d++) {
            $day = $monday->addDays($d);
            $slots = [];
            foreach (self::SLOTS as [$key, $first, $length]) {
                $from = $day->addHours($first);
                $to = $from->addHours($length);
                $asked = 0;
                for ($h = 0; $h < $length; $h++) {
                    $at = $from->addHours($h);
                    $asked = max($asked, $targets[$at->isoWeekday()][$at->hour]);
                }
                $inSlot = $shifts->filter(fn (DriverShift $s): bool => $s->starts_at->lt($to) && $s->ends_at->gt($from));
                $over = $to->lte($now);
                $worked = null;
                if ($over) {
                    // Drivers who checked in for a shift in the slot.
                    $worked = $inSlot->filter(fn (DriverShift $s): bool => $s->checked_in_at !== null)->pluck('driver_id')->unique()->count();
                }
                $planned = $inSlot->pluck('driver_id')->unique()->count();
                $slots[] = [
                    'slot' => $key,
                    'starts_at' => $from->toIso8601String(),
                    'ends_at' => $to->toIso8601String(),
                    'asked' => $asked,
                    'planned' => $planned,
                    'short' => max(0, $asked - $planned),
                    'over' => $over,
                    'worked' => $worked,
                ];
            }
            $days[] = ['date' => $day->toDateString(), 'today' => $day->isSameDay($now), 'slots' => $slots];
        }

        $people = $shifts->filter(fn (DriverShift $s): bool => $s->starts_at->lt($monday->addDays(7)->utc()))
            ->groupBy('driver_id')->map(fn (Collection $group): array => [
                'driver_id' => (string) $group->first()->driver?->public_id,
                'name' => $group->first()->driver?->user?->name,
                'shifts' => $group->map(fn (DriverShift $s): array => $this->shiftRow($s))->values()->all(),
            ])->sortBy('name')->values()->all();

        return [
            'week_start' => $monday->toDateString(),
            'timezone' => $tz,
            'days' => $days,
            'people' => $people,
            'requests' => $this->pending($fleet),
            'rules' => [
                'late_check_in_minutes' => self::lateCheckInMinutes(),
                'drivers_see_shifts_in' => 'driver_app',
                'swap' => 'driver_asks_company_approves',
            ],
            'can_copy_last_week' => DriverShift::query()->where('fleet_partner_id', $fleet->id)->where('status', 'booked')
                ->where('starts_at', '>=', $monday->subDays(7)->utc())->where('starts_at', '<', $monday->utc())->exists(),
        ];
    }

    /**
     * The shifts of the week before, booked again seven days later. Shifts
     * that would start in the past, overlap or belong to a driver who left
     * are skipped and counted.
     *
     * @return array{copied: int, skipped: int}
     */
    public function copyWeek(FleetPartner $fleet, string $start, User $actor): array
    {
        $tz = $this->timezone($fleet);
        $monday = CarbonImmutable::parse($start, $tz)->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();

        $previous = DriverShift::query()->where('fleet_partner_id', $fleet->id)->where('status', 'booked')
            ->where('starts_at', '>=', $monday->subDays(7)->utc())->where('starts_at', '<', $monday->utc())
            ->with('driver')->orderBy('starts_at')->get();

        $copied = 0;
        $skipped = 0;
        foreach ($previous as $shift) {
            $driver = $shift->driver;
            $startsAt = CarbonImmutable::instance($shift->starts_at)->addDays(7);
            if ($driver === null || (int) $driver->getAttribute('fleet_partner_id') !== (int) $fleet->id || $startsAt->lte(now())) {
                $skipped++;

                continue;
            }
            try {
                $this->shifts->book($fleet, $driver, $startsAt, CarbonImmutable::instance($shift->ends_at)->addDays(7), $actor);
                $copied++;
            } catch (DomainException) {
                $skipped++;
            }
        }

        $this->audit->record('fleet.shift.week_copied', $fleet, $actor, after: ['week_start' => $monday->toDateString(), 'copied' => $copied, 'skipped' => $skipped]);

        return ['copied' => $copied, 'skipped' => $skipped];
    }

    /** The driver went online: the shift going on now (or about to) is marked checked in, once. */
    public function checkIn(Driver $driver): void
    {
        if ($driver->getAttribute('fleet_partner_id') === null) {
            return;
        }

        DriverShift::query()->where('driver_id', $driver->id)->where('status', 'booked')->whereNull('checked_in_at')
            ->where('starts_at', '<=', now()->addMinutes(self::CHECK_IN_EARLY_MINUTES))->where('ends_at', '>', now())
            ->orderBy('starts_at')->limit(1)->update(['checked_in_at' => now()]);
    }

    /** The driver asks to give a shift away (swap) or for a day off. */
    public function ask(Driver $driver, string $kind, ?string $shiftPublicId, ?string $day, ?string $note): DriverShiftRequest
    {
        $fleet = $driver->fleetPartner ?? throw DomainException::of(ErrorCode::Forbidden);
        $tz = $this->timezone($fleet);
        $shift = null;
        $date = null;

        if ($kind === DriverShiftRequest::SWAP) {
            $shift = DriverShift::query()->where('driver_id', $driver->id)->where('public_id', (string) $shiftPublicId)
                ->where('status', 'booked')->where('starts_at', '>', now())->first();
            if ($shift === null) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['shift_id' => [__('Pick one of your booked shifts that has not started.')]]);
            }
        } else {
            $date = $day === null ? null : CarbonImmutable::parse($day, $tz)->startOfDay();
            $today = CarbonImmutable::now($tz)->startOfDay();
            if ($date === null || $date->lt($today) || $date->gt($today->addDays(DriverShifts::DAYS_AHEAD))) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['day' => [__('Pick a day in the next :days days.', ['days' => DriverShifts::DAYS_AHEAD])]]);
            }
        }

        $already = DriverShiftRequest::query()->where('driver_id', $driver->id)->where('status', DriverShiftRequest::PENDING)
            ->when($shift !== null, fn ($q) => $q->where('driver_shift_id', $shift->id))
            ->when($date !== null, fn ($q) => $q->whereDate('day', $date->toDateString()))
            ->exists();
        if ($already) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['kind' => [__('You already asked about this.')]]);
        }

        $request = DriverShiftRequest::create([
            'fleet_partner_id' => $fleet->id,
            'driver_id' => $driver->id,
            'kind' => $kind,
            'driver_shift_id' => $shift?->id,
            'day' => $date?->toDateString(),
            'note' => $note === null ? null : trim($note),
            'status' => DriverShiftRequest::PENDING,
        ]);
        $this->audit->record('fleet.shift_request.asked', $request, $driver->user, after: ['kind' => $kind]);

        return $request;
    }

    /**
     * The company approves or declines. Approving a swap cancels the shift,
     * and books it for another of its drivers when one is named; approving a
     * day off cancels the driver's shifts that day.
     */
    public function decide(DriverShiftRequest $request, bool $approve, ?string $note, ?Driver $giveTo, User $actor): DriverShiftRequest
    {
        DB::transaction(function () use ($request, $approve, $note, $giveTo, $actor): void {
            $locked = DriverShiftRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->getAttribute('status') !== DriverShiftRequest::PENDING) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['request' => [__('This request was already decided.')]]);
            }

            if ($approve) {
                $fleet = FleetPartner::query()->findOrFail($locked->getAttribute('fleet_partner_id'));
                if ($locked->getAttribute('kind') === DriverShiftRequest::SWAP) {
                    $shift = DriverShift::query()->find($locked->getAttribute('driver_shift_id'));
                    if ($shift !== null && $shift->getAttribute('status') === 'booked' && $shift->ends_at->gt(now())) {
                        $this->shifts->cancel($shift, $actor);
                        if ($giveTo !== null) {
                            $this->shifts->book($fleet, $giveTo, CarbonImmutable::instance($shift->starts_at), CarbonImmutable::instance($shift->ends_at), $actor);
                        }
                    }
                } else {
                    $tz = $this->timezone($fleet);
                    $day = CarbonImmutable::parse((string) $locked->day?->toDateString(), $tz)->startOfDay();
                    DriverShift::query()->where('driver_id', $locked->getAttribute('driver_id'))->where('status', 'booked')
                        ->where('starts_at', '>=', $day->utc())->where('starts_at', '<', $day->addDay()->utc())->where('ends_at', '>', now())
                        ->get()->each(fn (DriverShift $s) => $this->shifts->cancel($s, $actor));
                }
            }

            $locked->forceFill([
                'status' => $approve ? DriverShiftRequest::APPROVED : DriverShiftRequest::DECLINED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note === null ? null : trim($note),
            ])->save();
            $this->audit->record($approve ? 'fleet.shift_request.approved' : 'fleet.shift_request.declined', $locked, $actor, $note);
        });

        $request->refresh();
        $driver = $request->driver;
        $fleetName = (string) FleetPartner::query()->whereKey($request->getAttribute('fleet_partner_id'))->value('name');
        if ($driver !== null) {
            app(EventBus::class)->notify((int) $driver->user_id, 'driver', [
                EventBus::translatable(':fleet'),
                $approve ? EventBus::translatable('Your shift request was approved.') : EventBus::translatable('Your shift request was declined.'),
            ], ['fleet' => $fleetName], ['type' => 'fleet.shift_request', 'request_id' => $request->public_id]);
        }

        return $request;
    }

    /** @return list<array<string, mixed>> */
    public function pending(FleetPartner $fleet): array
    {
        return DriverShiftRequest::query()->where('fleet_partner_id', $fleet->id)->where('status', DriverShiftRequest::PENDING)
            ->with(['driver.user:id,name', 'shift'])->orderBy('id')->limit(50)->get()
            ->map(fn (DriverShiftRequest $r): array => $this->requestRow($r))->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function forDriver(Driver $driver): array
    {
        return DriverShiftRequest::query()->where('driver_id', $driver->id)->with('shift')
            ->orderByDesc('id')->limit(20)->get()
            ->map(fn (DriverShiftRequest $r): array => $this->requestRow($r))->values()->all();
    }

    /** @return array<string, mixed> */
    public function requestRow(DriverShiftRequest $r): array
    {
        return [
            'id' => (string) $r->public_id,
            'kind' => (string) $r->getAttribute('kind'),
            'status' => (string) $r->getAttribute('status'),
            'driver' => ['id' => $r->driver?->public_id, 'name' => $r->driver?->user?->name],
            'shift' => $r->shift === null ? null : $this->shiftRow($r->shift),
            'day' => $r->day?->toDateString(),
            'note' => $r->getAttribute('note'),
            'decision_note' => $r->getAttribute('decision_note'),
            'asked_at' => $r->created_at?->toIso8601String(),
            'decided_at' => $r->decided_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function shiftRow(DriverShift $s): array
    {
        $late = $s->checked_in_at !== null && $s->checked_in_at->gt($s->starts_at->copy()->addMinutes(self::lateCheckInMinutes()));

        return [
            'id' => (string) $s->public_id,
            'starts_at' => $s->starts_at->toIso8601String(),
            'ends_at' => $s->ends_at->toIso8601String(),
            'checked_in_at' => $s->checked_in_at?->toIso8601String(),
            'late_check_in' => $late,
            'cancellable' => $s->ends_at->gt(now()),
        ];
    }

    /** @return array<int, list<int>> drivers wanted per ISO weekday and hour */
    private function targets(FleetPartner $fleet): array
    {
        $by = [];
        for ($w = 1; $w <= 7; $w++) {
            $by[$w] = array_fill(0, 24, 0);
        }
        foreach (FleetShiftTarget::query()->where('fleet_partner_id', $fleet->id)->get() as $t) {
            $by[(int) $t->weekday][(int) $t->hour] = (int) $t->drivers_needed;
        }

        return $by;
    }

    private function timezone(FleetPartner $fleet): string
    {
        return (string) ($fleet->city?->getAttribute('timezone') ?? config('app.timezone'));
    }
}
