<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Application\Realtime\EventBus;
use App\Application\Restaurants\BranchState;
use App\Domain\Menus\Availability;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\BranchMenuItem;
use App\Models\MenuItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * StoreControls on today's branch fields, the same ones the owner portal's
 * busy and closure buttons write (Owner\BranchController). Every change is
 * in the audit trail, with no person as actor and "POS: <provider>" as why.
 */
final class CurrentStoreControls implements StoreControls
{
    public function __construct(
        private readonly BranchState $states,
        private readonly AuditLogger $audit,
        private readonly EventBus $events,
    ) {}

    public function state(Branch $branch): array
    {
        $now = CarbonImmutable::now('UTC');
        $state = $this->states->describe($branch, at: $now);

        $status = match ($state['code']) {
            BranchState::OPEN => self::OPEN,
            BranchState::BUSY => self::BUSY,
            BranchState::PAUSED => self::PAUSED,
            BranchState::UNAVAILABLE => self::UNAVAILABLE,
            default => self::CLOSED,
        };

        $pause = $branch->closures()
            ->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->orderByDesc('starts_at')
            ->first();

        return [
            'status' => $status,
            'opens_at' => $state['opens_at'],
            'busy' => $branch->isBusy() ? [
                'extra_minutes' => (int) $branch->getAttribute('busy_extra_minutes'),
                'until' => $branch->getAttribute('busy_until')?->toIso8601String(),
            ] : null,
            'paused_until' => $pause instanceof BranchClosure ? $pause->ends_at?->toIso8601String() : null,
        ];
    }

    public function setBusy(Branch $branch, int $extraMinutes, int $forMinutes, string $who): void
    {
        $until = now()->addMinutes($forMinutes);
        $branch->forceFill(['busy_extra_minutes' => $extraMinutes, 'busy_until' => $until])->save();
        $this->audit->record('branch.busy', $branch, null, $who, after: ['extra_minutes' => $extraMinutes, 'until' => $until->toIso8601String()]);
        app(CatalogueCache::class)->bump();
    }

    public function endBusy(Branch $branch, string $who): void
    {
        if (! $branch->isBusy()) {
            return;
        }

        $branch->forceFill(['busy_extra_minutes' => 0, 'busy_until' => null])->save();
        $this->audit->record('branch.busy_ended', $branch, null, $who);
        app(CatalogueCache::class)->bump();
    }

    public function pause(Branch $branch, ?CarbonImmutable $until, string $reason, string $who): void
    {
        DB::transaction(function () use ($branch, $until, $reason, $who): void {
            // One pause at a time: a new one replaces the one in force.
            $this->endPauses($branch);

            BranchClosure::create([
                'branch_id' => $branch->id,
                'starts_at' => now(),
                'ends_at' => $until,
                'reason' => mb_substr($reason, 0, 255),
                'created_by' => null,
            ]);

            $this->audit->record('branch.closed', $branch, null, $who, after: ['ends_at' => $until?->toIso8601String(), 'reason' => $reason]);
        });

        app(CatalogueCache::class)->bump();
    }

    public function resume(Branch $branch, string $who): bool
    {
        $ended = $this->endPauses($branch);

        if ($ended > 0) {
            $this->audit->record('branch.reopened', $branch, null, $who);
            app(CatalogueCache::class)->bump();
        }

        return $ended > 0;
    }

    public function snooze(Branch $branch, MenuItem $item, ?CarbonImmutable $until): void
    {
        $setting = BranchMenuItem::firstOrNew(['branch_id' => $branch->id, 'menu_item_id' => $item->id]);
        // Sold out until a time: the same state as "out of stock until the
        // next opening", with the time the POS gave instead.
        $setting->availability = Availability::OutOfStockUntilOpen;
        $setting->out_of_stock_until = $until?->toMutable();
        $setting->save();

        $this->events->restaurantAvailabilityChanged($branch);
    }

    public function unsnooze(Branch $branch, MenuItem $item): void
    {
        $setting = BranchMenuItem::query()->where('branch_id', $branch->id)->where('menu_item_id', $item->id)->first();

        // Only a sold-out dish comes back: one the restaurant hid stays hidden.
        if ($setting === null || $setting->availability !== Availability::OutOfStockUntilOpen) {
            return;
        }

        $setting->availability = Availability::Available;
        $setting->out_of_stock_until = null;
        $setting->save();

        $this->events->restaurantAvailabilityChanged($branch);
    }

    private function endPauses(Branch $branch): int
    {
        $now = now();
        $ended = BranchClosure::query()->where('branch_id', $branch->id)
            ->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->update(['ends_at' => $now, 'updated_at' => $now]);

        return (int) $ended;
    }
}
