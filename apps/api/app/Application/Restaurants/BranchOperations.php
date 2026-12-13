<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The kitchen's live controls (restaurant ops, item 2): busy mode, pausing,
 * and their ending by themselves.
 *
 * Busy keeps taking orders with N extra minutes on the wait; a pause takes
 * none until it ends. Both end at a set time without anyone touching them -
 * Deliverect makes a store reopen by hand, and a forgotten pause is the most
 * expensive mistake a small kitchen makes. Starting, ending and running out
 * are all in the audit log.
 */
final class BranchOperations
{
    /** The busy choices the portal offers, in minutes. */
    public const BUSY_CHOICES = [15, 30, 45];

    /** The pause choices the portal offers, in minutes; "rest of the day" besides. */
    public const PAUSE_CHOICES = [15, 30, 60];

    public function __construct(
        private readonly BranchSchedule $schedule,
        private readonly AuditLogger $audit,
        private readonly CatalogueCache $cache,
    ) {}

    /**
     * Busy for a while. With no length given, until today's service ends -
     * the closing time of the last service that starts today, even when that
     * runs past midnight - as the portal promises (staging report, item 4).
     * A chosen length is capped at the configured maximum; the end of the
     * service is not, because a branch open 09:00 to 23:00 that goes busy at
     * 07:51 must stay busy until 23:00, not 19:51.
     *
     * With no service left today there is nothing to slow down, so it is
     * refused with a plain message instead of guessing a length.
     */
    public function busy(Branch $branch, int $extraMinutes, ?int $forMinutes, ?User $actor): Branch
    {
        $now = CarbonImmutable::now();

        if ($forMinutes === null) {
            $until = $this->schedule->endOfTodaysTrading($branch, $now);

            if ($until === null) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'extra_minutes' => [__('The branch has no more opening hours today, so there is no service to mark as busy.')],
                ]);
            }
        } else {
            $until = $now->addMinutes(min($forMinutes, (int) config('orders.busy_max_hours', 12) * 60));
        }

        $branch->forceFill([
            'busy_extra_minutes' => $extraMinutes,
            'busy_until' => $until,
            'busy_started_at' => $now,
        ])->save();

        $this->audit->record('branch.busy', $branch, $actor, after: [
            'extra_minutes' => $extraMinutes,
            'until' => $until->toIso8601String(),
        ]);

        // Menus and restaurant lists show the new wait at once.
        $this->cache->bump();

        return $branch;
    }

    public function endBusy(Branch $branch, ?User $actor): Branch
    {
        if ($branch->isBusy()) {
            $branch->forceFill(['busy_extra_minutes' => 0, 'busy_until' => null, 'busy_started_at' => null])->save();
            $this->audit->record('branch.busy_ended', $branch, $actor);
            $this->cache->bump();
        }

        return $branch;
    }

    /**
     * Stop taking orders for $minutes, or ($minutes null) for the rest of
     * today's trading. A pause already running is replaced, not stacked.
     */
    public function pause(Branch $branch, ?int $minutes, ?string $reason, User $actor): BranchClosure
    {
        $now = CarbonImmutable::now();

        if ($minutes === null) {
            $endsAt = $this->schedule->endOfTodaysTrading($branch, $now);

            if ($endsAt === null) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'until' => [__('The branch has no more opening hours today, so there is nothing to pause.')],
                ]);
            }
        } else {
            $endsAt = $now->addMinutes($minutes);
        }

        $closure = DB::transaction(function () use ($branch, $now, $endsAt, $reason, $actor): BranchClosure {
            $this->endActivePauses($branch, $now);

            return BranchClosure::create([
                'branch_id' => $branch->id,
                'kind' => BranchClosure::PAUSE,
                'starts_at' => $now,
                'ends_at' => $endsAt,
                'reason' => $reason ?? 'paused',
                'created_by' => $actor->id,
            ]);
        });

        $this->audit->record('branch.paused', $branch, $actor, $reason, after: [
            'until' => $endsAt->toIso8601String(),
            'rest_of_day' => $minutes === null,
        ]);
        $this->cache->bump();

        return $closure;
    }

    /** End a running pause now ("Resume orders"). */
    public function resume(Branch $branch, User $actor): void
    {
        if ($this->endActivePauses($branch, CarbonImmutable::now()) > 0) {
            $this->audit->record('branch.resumed', $branch, $actor);
            $this->cache->bump();
        }
    }

    /** The pause in force now, if any. */
    public function activePause(Branch $branch): ?BranchClosure
    {
        return $branch->closures()
            ->where('kind', BranchClosure::PAUSE)
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByDesc('starts_at')
            ->first();
    }

    /**
     * The busy and pause state the portal shows, with the seconds left for
     * its countdown.
     *
     * @return array{busy: ?array{extra_minutes: int, started_at: ?string, until: ?string, seconds_left: int}, pause: ?array{id: string, started_at: string, until: ?string, seconds_left: ?int, reason: string}, busy_choices: list<int>, pause_choices: list<int>}
     */
    public function status(Branch $branch): array
    {
        $now = CarbonImmutable::now();
        $pause = $this->activePause($branch);
        $busyUntil = $branch->getAttribute('busy_until');

        return [
            'busy' => $branch->isBusy() ? [
                'extra_minutes' => (int) $branch->getAttribute('busy_extra_minutes'),
                'started_at' => $branch->getAttribute('busy_started_at')?->toIso8601String(),
                'until' => $busyUntil?->toIso8601String(),
                'seconds_left' => max(0, (int) $busyUntil->getTimestamp() - $now->getTimestamp()),
            ] : null,
            'pause' => $pause === null ? null : [
                'id' => (string) $pause->public_id,
                'started_at' => $pause->starts_at->toIso8601String(),
                'until' => $pause->ends_at?->toIso8601String(),
                'seconds_left' => $pause->ends_at === null ? null : max(0, $pause->ends_at->getTimestamp() - $now->getTimestamp()),
                'reason' => (string) $pause->reason,
            ],
            'busy_choices' => self::BUSY_CHOICES,
            'pause_choices' => self::PAUSE_CHOICES,
        ];
    }

    /**
     * Busy modes and closures that ran out by themselves, written down once
     * each (the scheduled restaurants:operations sweep). Busy mode already
     * stops counting at its end; this clears it and puts the end on record.
     *
     * @return array{busy_ended: int, closures_ended: int}
     */
    public function recordExpiries(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $busy = 0;
        $closures = 0;

        Branch::query()->whereNotNull('busy_until')->where('busy_until', '<=', $now)->lazyById(200)
            ->each(function (Branch $branch) use ($now, &$busy): void {
                $cleared = Branch::whereKey($branch->id)->whereNotNull('busy_until')->where('busy_until', '<=', $now)
                    ->update(['busy_extra_minutes' => 0, 'busy_until' => null, 'busy_started_at' => null]);

                if ($cleared > 0) {
                    $busy++;
                    $this->audit->record('branch.busy_expired', $branch, null, 'Ended by itself at the time set.');
                }
            });

        BranchClosure::query()->whereNotNull('ends_at')->where('ends_at', '<=', $now)->whereNull('ended_reason')
            ->with('branch')->lazyById(200)
            ->each(function (BranchClosure $closure) use (&$closures): void {
                $marked = BranchClosure::whereKey($closure->id)->whereNull('ended_reason')
                    ->update(['ended_reason' => BranchClosure::ENDED_EXPIRED]);

                if ($marked > 0 && $closure->branch instanceof Branch) {
                    $closures++;
                    $this->audit->record(
                        $closure->isPause() ? 'branch.pause_expired' : 'branch.reopened_automatically',
                        $closure->branch,
                        null,
                        'Ended by itself at the time set.',
                        after: ['ended_at' => $closure->ends_at?->toIso8601String()],
                    );
                }
            });

        if ($busy + $closures > 0) {
            $this->cache->bump();
        }

        return ['busy_ended' => $busy, 'closures_ended' => $closures];
    }

    private function endActivePauses(Branch $branch, CarbonImmutable $now): int
    {
        $ended = 0;

        foreach ($branch->closures()->where('kind', BranchClosure::PAUSE)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))->get() as $pause) {
            if ($pause->starts_at->gt($now)) {
                $pause->delete();
            } else {
                $pause->forceFill(['ends_at' => $now, 'ended_reason' => BranchClosure::ENDED_REOPENED])->save();
            }
            $ended++;
        }

        return $ended;
    }
}
