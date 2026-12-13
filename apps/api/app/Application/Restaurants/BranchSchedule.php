<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Cities\CityDirectory;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchSpecialDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * When a branch is actually open.
 *
 * This is what "out of stock until next opening" resolves against, so it has
 * to be right about the awkward cases rather than the easy one: kitchens that
 * close between lunch and dinner, closures that start mid-service, branches
 * that trade past midnight, and branches shut indefinitely.
 *
 * Opening hours may differ by channel (restaurant ops, item 1): rows for
 * delivery only or pickup only replace the rows for all orders for that
 * channel, and a channel with no rows of its own follows the rows for all
 * orders. Special days replace the week's hours for one date. Asked with no
 * channel, the answer is "open for at least one of them".
 *
 * Everything is computed in the branch's own timezone and returned in UTC.
 * Kinshasa is UTC+1 with no daylight saving, but the calculation must not
 * depend on that - a second city with DST would otherwise drift twice a year.
 */
final class BranchSchedule
{
    /**
     * How far ahead to look. A branch with no opening inside this window is
     * reported as having no next opening rather than a far-future guess.
     */
    private const HORIZON_DAYS = 14;

    public function isOpen(Branch $branch, ?CarbonImmutable $at = null, ?string $channel = null): bool
    {
        $at ??= CarbonImmutable::now('UTC');

        foreach ($this->openIntervals($branch, $at, $channel) as [$start, $end]) {
            if ($at->gte($start) && $at->lt($end)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The next instant the branch is open, or null if there is none inside the
     * horizon. Returns the given moment when the branch is already open.
     */
    public function nextOpeningAt(Branch $branch, ?CarbonImmutable $at = null, ?string $channel = null): ?CarbonImmutable
    {
        $at ??= CarbonImmutable::now('UTC');

        foreach ($this->openIntervals($branch, $at, $channel) as [$start, $end]) {
            if ($end->lte($at)) {
                continue;
            }

            return $start->lte($at) ? $at : $start;
        }

        return null;
    }

    /**
     * The start of the next service *after* the one running now.
     *
     * Distinct from nextOpeningAt, and the distinction matters: when a branch
     * is currently open, nextOpeningAt correctly answers "now". That is the
     * wrong answer for a sold-out item, which must come back when the kitchen
     * next opens - tomorrow morning - not the instant it was marked. Using
     * nextOpeningAt here would expire every hold immediately during service.
     *
     * When the branch is already closed the two agree.
     */
    public function openingAfterCurrentService(Branch $branch, ?CarbonImmutable $at = null, ?string $channel = null): ?CarbonImmutable
    {
        $at ??= CarbonImmutable::now('UTC');

        foreach ($this->openIntervals($branch, $at, $channel) as [$start, $end]) {
            if ($at->gte($start) && $at->lt($end)) {
                // Inside a service: look again from the moment it closes.
                return $this->nextOpeningAt($branch, $end, $channel);
            }
        }

        return $this->nextOpeningAt($branch, $at, $channel);
    }

    /**
     * When today's service ends, or null when no service is left today.
     * "Pause for the rest of the day" and busy mode last until the last
     * service that starts today ends (restaurant ops, item 2), even past
     * midnight; inside a service that began yesterday, until that one ends.
     */
    public function endOfTodaysTrading(Branch $branch, ?CarbonImmutable $at = null): ?CarbonImmutable
    {
        $at ??= CarbonImmutable::now('UTC');
        $today = $at->setTimezone($this->timezone($branch))->startOfDay();
        $tomorrow = $today->addDay()->utc();
        $end = null;

        // Windows from the weekly hours and special days, closures ignored:
        // the pause is itself the closure.
        $windows = $this->tradingWindows($branch, $at, null);

        // At 01:00 inside last night's service (18:00 to 02:00), "today's
        // service" is that one: it ends at 02:00, not after tonight's.
        foreach ($windows as [$start, $stop]) {
            if ($start->lt($today->utc()) && $start->lte($at) && $stop->gt($at)) {
                return $stop->min($at->addDay());
            }
        }

        foreach ($windows as [$start, $stop]) {
            if ($stop->gt($at) && $start->lt($tomorrow)) {
                $end = $end === null ? $stop : $end->max($stop);
            }
        }

        // Days open round the clock join into one long window; stop a day
        // later at the most so nothing "for today" runs on for weeks.
        return $end?->min($at->addDay());
    }

    /**
     * The open windows that overlap [from, to), clipped to it, in order.
     *
     * For orders for later (tracker G-124): the slots a customer may choose
     * are built from these, so they follow the weekly hours, split services
     * and closures exactly as "open now" does.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function openWindows(Branch $branch, CarbonImmutable $from, CarbonImmutable $to, ?string $channel = null): array
    {
        $windows = [];

        foreach ($this->openIntervals($branch, $from, $channel) as [$start, $end]) {
            if ($end->lte($from) || $start->gte($to)) {
                continue;
            }

            $windows[] = [$start->max($from), $end->min($to)];
        }

        return $windows;
    }

    /**
     * Trading windows with closures subtracted, in order.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function openIntervals(Branch $branch, CarbonImmutable $at, ?string $channel = null): array
    {
        $intervals = $this->tradingWindows($branch, $at, $channel);

        foreach ($this->closures($branch, $at) as [$closureStart, $closureEnd]) {
            $remaining = [];

            foreach ($intervals as [$start, $end]) {
                // No overlap - the window survives untouched.
                if ($end->lte($closureStart) || $start->gte($closureEnd)) {
                    $remaining[] = [$start, $end];

                    continue;
                }

                // The part before the closure begins, if any. A closure that
                // starts mid-service leaves the branch open until it lands.
                if ($start->lt($closureStart)) {
                    $remaining[] = [$start, $closureStart];
                }

                // And the part after it lifts - this is what reopens a branch
                // partway through a service rather than at tomorrow's opening.
                if ($end->gt($closureEnd)) {
                    $remaining[] = [$closureEnd, $end];
                }
            }

            $intervals = $remaining;
        }

        usort($intervals, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $intervals;
    }

    /**
     * The weekly schedule and special days expanded into concrete UTC
     * instants, for one channel or (null) for any.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function tradingWindows(Branch $branch, CarbonImmutable $at, ?string $channel): array
    {
        $timezone = $this->timezone($branch);

        // Starts a day early so a window that opened last night and runs past
        // midnight is still counted as covering this morning.
        $day = $at->setTimezone($timezone)->startOfDay()->subDay();

        $hours = $branch->hours()->get();
        $special = $branch->specialDays()
            ->whereBetween('date', [$day->toDateString(), $day->addDays(self::HORIZON_DAYS + 1)->toDateString()])
            ->get();

        if ($hours->isEmpty() && $special->isEmpty()) {
            return [];
        }

        // With no channel asked: each channel in use, put together.
        $splits = $hours->contains(fn (BranchHour $h): bool => $h->getAttribute('channel') !== BranchHour::ALL)
            || $special->contains(fn (BranchSpecialDay $d): bool => $d->getAttribute('channel') !== BranchHour::ALL);
        $channels = match (true) {
            $channel !== null && $channel !== BranchHour::ALL => [$channel],
            $channel === null && $splits => [BranchHour::DELIVERY, BranchHour::PICKUP],
            default => [BranchHour::ALL],
        };

        $windows = [];

        foreach ($channels as $c) {
            // A channel with no weekly rows of its own follows the rows for
            // all orders, for the whole week.
            $weekly = $hours->where('channel', $c);
            if ($weekly->isEmpty()) {
                $weekly = $hours->where('channel', BranchHour::ALL);
            }

            for ($offset = 0; $offset <= self::HORIZON_DAYS + 1; $offset++) {
                $date = $day->addDays($offset);

                foreach ($this->slotsOn($date, $c, $weekly, $special) as [$opens, $closes]) {
                    $start = $this->applyTime($date, $opens);
                    $end = $this->applyTime($date, $closes);

                    // A closing time at or before the opening time means the
                    // service runs past midnight into the next day.
                    if ($end->lte($start)) {
                        $end = $end->addDay();
                    }

                    $windows[] = [$start->utc(), $end->utc()];
                }
            }
        }

        return $this->merge($windows);
    }

    /**
     * The (opens, closes) slots of one local date for one channel: the
     * special day's when there is one - for that channel, else for all
     * orders - and the week's otherwise.
     *
     * @param  Collection<int, BranchHour>  $weekly
     * @param  Collection<int, BranchSpecialDay>  $special
     * @return list<array{0: string, 1: string}>
     */
    private function slotsOn(CarbonImmutable $date, string $channel, Collection $weekly, Collection $special): array
    {
        $onDate = $special->filter(fn (BranchSpecialDay $d): bool => $d->date->toDateString() === $date->toDateString());
        $rows = $onDate->where('channel', $channel);
        if ($rows->isEmpty() && $channel !== BranchHour::ALL) {
            $rows = $onDate->where('channel', BranchHour::ALL);
        }

        if ($rows->isNotEmpty()) {
            // Closed all day wins over any slot set for the same date.
            if ($rows->contains(fn (BranchSpecialDay $d): bool => (bool) $d->getAttribute('closed'))) {
                return [];
            }

            return $rows->map(fn (BranchSpecialDay $d): array => [(string) $d->getAttribute('opens_at'), (string) $d->getAttribute('closes_at')])
                ->values()->all();
        }

        $weekday = $date->dayOfWeekIso - 1; // 0 = Monday

        return $weekly->where('weekday', $weekday)
            ->map(fn (BranchHour $h): array => [(string) $h->opens_at, (string) $h->closes_at])
            ->values()->all();
    }

    /**
     * Sorted, with overlapping or touching windows joined: delivery 10-14
     * and pickup 12-16 are one stretch of "open for something".
     *
     * @param  array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>  $windows
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function merge(array $windows): array
    {
        usort($windows, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($windows as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start->lte($merged[$last][1])) {
                $merged[$last][1] = $merged[$last][1]->max($end);

                continue;
            }
            $merged[] = [$start, $end];
        }

        return $merged;
    }

    private function timezone(Branch $branch): string
    {
        return (string) ($branch->timezone ?: app(CityDirectory::class)->timezone((int) $branch->city_id));
    }

    /**
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function closures(Branch $branch, CarbonImmutable $at): array
    {
        $horizonEnd = $at->addDays(self::HORIZON_DAYS + 2);

        return $branch->closures()
            ->where('starts_at', '<', $horizonEnd)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at->subDay()))
            ->get()
            ->map(fn ($closure): array => [
                CarbonImmutable::parse($closure->starts_at)->utc(),
                // An open-ended closure blocks everything to the horizon, so
                // nextOpeningAt returns null rather than inventing a date.
                $closure->ends_at === null
                    ? $horizonEnd
                    : CarbonImmutable::parse($closure->ends_at)->utc(),
            ])
            ->all();
    }

    private function applyTime(CarbonImmutable $date, string $time): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $date->setTime($h, $m);
    }
}
