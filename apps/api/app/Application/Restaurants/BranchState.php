<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Cities\CityDirectory;
use App\Models\Branch;
use App\Models\Restaurant;
use Carbon\CarbonImmutable;

/**
 * One plain answer to "can I order from this branch now, and if not, when?"
 * (customer app audit, P0 item 1).
 *
 * The app used to piece this together from is_open, orderable and a busy
 * flag that only the menu sent, and it showed almost nothing: a busy kitchen
 * looked normal, a closed one looked open until the customer reached the add
 * button. This decides it once, on the server, from the branch status, the
 * opening hours, any temporary closure (a pause) and busy mode:
 *
 * - open: taking orders as usual.
 * - busy: taking orders, with extra_minutes on the wait. Never "closed".
 * - paused: a temporary closure is on and the branch reopens later today,
 *   at opens_at; with no end set, opens_at is null ("until further notice").
 * - closed: outside opening hours, opens again later today at opens_at.
 * - closed_today: no more opening today; opens_at is the next one, if any
 *   within two weeks.
 * - unavailable: the branch or the restaurant is switched off.
 *
 * "Today" is the branch's own day, in its own timezone. The hours are the
 * delivery hours unless another channel is asked for (restaurant ops,
 * item 1): pickup_state on the menu asks for pickup.
 */
final class BranchState
{
    public const OPEN = 'open';

    public const BUSY = 'busy';

    public const PAUSED = 'paused';

    public const CLOSED = 'closed';

    public const CLOSED_TODAY = 'closed_today';

    public const UNAVAILABLE = 'unavailable';

    public function __construct(private readonly BranchSchedule $schedule) {}

    /**
     * @param  bool|null  $isOpen  already worked out by the caller, to save asking twice
     * @param  CarbonImmutable|null  $nextOpeningAt  likewise, when the branch is closed
     * @return array{code: string, opens_at: ?string, extra_minutes: ?int}
     */
    public function describe(Branch $branch, ?bool $isOpen = null, ?CarbonImmutable $nextOpeningAt = null, ?CarbonImmutable $at = null, ?string $channel = 'delivery'): array
    {
        $at ??= CarbonImmutable::now('UTC');
        $restaurant = $branch->getRelationValue('restaurant') ?? $branch->restaurant()->first();

        if ($branch->status !== 'active' || ! $restaurant instanceof Restaurant || ! $restaurant->status->isOrderable()) {
            return self::answer(self::UNAVAILABLE);
        }

        $isOpen ??= $this->schedule->isOpen($branch, $at, $channel);

        if ($isOpen) {
            return $branch->isBusy()
                ? self::answer(self::BUSY, extraMinutes: (int) $branch->getAttribute('busy_extra_minutes'))
                : self::answer(self::OPEN);
        }

        $opensAt = $nextOpeningAt ?? $this->schedule->nextOpeningAt($branch, $at, $channel);
        $paused = $branch->closures()
            ->where('starts_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))
            ->orderByDesc('starts_at')
            ->first();

        // A pause with no end set: back when the owner says so.
        if ($paused !== null && $paused->ends_at === null) {
            return self::answer(self::PAUSED);
        }

        // Paused from the busy controls (restaurant ops, item 2): "Paused,
        // opens at ..." even when that is tomorrow - after "rest of the
        // day" - rather than looking like an ordinary closed evening.
        if ($paused !== null && $paused->isPause()) {
            return self::answer(self::PAUSED, $opensAt);
        }

        $reopensToday = $opensAt !== null && $this->sameLocalDay($branch, $opensAt, $at);

        if (! $reopensToday) {
            return self::answer(self::CLOSED_TODAY, $opensAt);
        }

        return self::answer($paused !== null ? self::PAUSED : self::CLOSED, $opensAt);
    }

    private function sameLocalDay(Branch $branch, CarbonImmutable $a, CarbonImmutable $b): bool
    {
        $zone = (string) ($branch->timezone ?: app(CityDirectory::class)->timezone((int) $branch->city_id));

        return $a->setTimezone($zone)->toDateString() === $b->setTimezone($zone)->toDateString();
    }

    /** @return array{code: string, opens_at: ?string, extra_minutes: ?int} */
    private static function answer(string $code, ?CarbonImmutable $opensAt = null, ?int $extraMinutes = null): array
    {
        return [
            'code' => $code,
            'opens_at' => $opensAt?->toIso8601String(),
            'extra_minutes' => $extraMinutes,
        ];
    }
}
