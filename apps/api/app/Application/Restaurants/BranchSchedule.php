<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Cities\CityDirectory;
use App\Models\Branch;
use Carbon\CarbonImmutable;

/**
 * When a branch is actually open.
 *
 * This is what "out of stock until next opening" resolves against, so it has
 * to be right about the awkward cases rather than the easy one: kitchens that
 * close between lunch and dinner, closures that start mid-service, branches
 * that trade past midnight, and branches shut indefinitely.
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

    public function isOpen(Branch $branch, ?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now('UTC');

        foreach ($this->openIntervals($branch, $at) as [$start, $end]) {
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
    public function nextOpeningAt(Branch $branch, ?CarbonImmutable $at = null): ?CarbonImmutable
    {
        $at ??= CarbonImmutable::now('UTC');

        foreach ($this->openIntervals($branch, $at) as [$start, $end]) {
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
    public function openingAfterCurrentService(Branch $branch, ?CarbonImmutable $at = null): ?CarbonImmutable
    {
        $at ??= CarbonImmutable::now('UTC');

        foreach ($this->openIntervals($branch, $at) as [$start, $end]) {
            if ($at->gte($start) && $at->lt($end)) {
                // Inside a service: look again from the moment it closes.
                return $this->nextOpeningAt($branch, $end);
            }
        }

        return $this->nextOpeningAt($branch, $at);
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
    public function openWindows(Branch $branch, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $windows = [];

        foreach ($this->openIntervals($branch, $from) as [$start, $end]) {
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
    private function openIntervals(Branch $branch, CarbonImmutable $at): array
    {
        $intervals = $this->tradingWindows($branch, $at);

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
     * The weekly schedule expanded into concrete UTC instants.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function tradingWindows(Branch $branch, CarbonImmutable $at): array
    {
        $hours = $branch->hours()->get();

        if ($hours->isEmpty()) {
            return [];
        }

        $timezone = $branch->timezone ?: app(CityDirectory::class)->timezone((int) $branch->city_id);
        $windows = [];

        // Starts a day early so a window that opened last night and runs past
        // midnight is still counted as covering this morning.
        $day = $at->setTimezone($timezone)->startOfDay()->subDay();

        for ($offset = 0; $offset <= self::HORIZON_DAYS + 1; $offset++) {
            $date = $day->addDays($offset);
            $weekday = $date->dayOfWeekIso - 1; // 0 = Monday

            foreach ($hours->where('weekday', $weekday) as $hour) {
                $start = $this->applyTime($date, (string) $hour->opens_at);
                $end = $this->applyTime($date, (string) $hour->closes_at);

                // A closing time at or before the opening time means the
                // service runs past midnight into the next day.
                if ($end->lte($start)) {
                    $end = $end->addDay();
                }

                $windows[] = [$start->utc(), $end->utc()];
            }
        }

        usort($windows, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $windows;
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
