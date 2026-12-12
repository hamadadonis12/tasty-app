<?php

declare(strict_types=1);

namespace App\Application\Promotions;

use App\Application\Restaurants\BranchSchedule;
use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Promotions\PromotionState;
use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Branch;
use App\Models\Promotion;
use Illuminate\Support\Collection;

/**
 * The order Explore presents restaurants in.
 *
 * One service, used by both the Customer Explore API and the administrator's
 * preview. That is deliberate: a preview computed by separate code would
 * eventually disagree with reality, and an administrator would be making
 * decisions from a picture that was never true.
 */
final class ExploreRanking
{
    public function __construct(private readonly BranchSchedule $schedule) {}

    /**
     * Promoted branches first, then everything else.
     *
     * @param  Collection<int, Branch>  $branches  the ordinary result set
     * @return Collection<int, array{branch: Branch, promotion: ?Promotion, promoted: bool, priority: ?int, orderable: bool}>
     */
    public function order(Collection $branches, PromotionPlacement $placement, ?string $customerCell = null): Collection
    {
        $promotions = $this->eligiblePromotions($placement);

        $decorated = $branches->map(function (Branch $branch) use ($promotions, $customerCell): array {
            $promotion = $this->promotionFor($branch, $promotions);

            return [
                'branch' => $branch,
                'promotion' => $promotion,
                'promoted' => $promotion !== null,
                'priority' => $promotion?->priority,
                /*
                 * Whether a customer could actually order from it right now.
                 *
                 * Carried alongside the promotion rather than folded into it,
                 * because a promotion must never make a closed branch look
                 * orderable - the whole point of promotion is placement, not
                 * permission.
                 */
                'orderable' => $this->isOrderable($branch, $customerCell),
            ];
        });

        return $decorated->sort($this->comparator(...))->values();
    }

    /**
     * Promotions that could currently place something.
     *
     * The window is re-checked here rather than trusted from the state column.
     * The scheduler moves states on a timer; if it is late, or a restaurant
     * was suspended a minute ago, this is what stops an expired or ineligible
     * promotion still being honoured.
     *
     * @return Collection<int, Promotion>
     */
    public function eligiblePromotions(PromotionPlacement $placement): Collection
    {
        return Promotion::query()
            ->where('placement', $placement)
            ->where('state', PromotionState::Active)
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->whereHas('restaurant', fn ($q) => $q->where('status', RestaurantStatus::Active))
            ->with(['restaurant', 'branch'])
            ->get();
    }

    private function promotionFor(Branch $branch, Collection $promotions): ?Promotion
    {
        return $promotions
            ->filter(fn (Promotion $p): bool => $p->restaurant_id === $branch->restaurant_id
                && ($p->branch_id === null || $p->branch_id === $branch->id))
            // A branch-specific promotion beats a restaurant-wide one, and
            // among equals the higher priority wins.
            ->sort(fn (Promotion $a, Promotion $b): int => [$b->branch_id !== null, $b->priority, -$b->id]
                <=> [$a->branch_id !== null, $a->priority, -$a->id])
            ->first();
    }

    /**
     * Promoted before ordinary; higher priority first; then a stable fallback.
     *
     * The final key is the branch id, so two promotions at the same priority
     * come out in the same order on every request instead of shuffling
     * according to whatever the database felt like returning.
     */
    private function comparator(array $a, array $b): int
    {
        return [! $a['promoted'], -($a['priority'] ?? 0), $a['branch']->id]
            <=> [! $b['promoted'], -($b['priority'] ?? 0), $b['branch']->id];
    }

    /**
     * A promotion cannot override availability or delivery-zone rules.
     */
    private function isOrderable(Branch $branch, ?string $customerCell): bool
    {
        if (! $branch->restaurant->status->isOrderable()) {
            return false;
        }

        if ($branch->status !== 'active') {
            return false;
        }

        // Promoted for delivering here: the delivery hours (restaurant ops, item 1).
        if (! $this->schedule->isOpen($branch, channel: 'delivery')) {
            return false;
        }

        $zone = $branch->deliveryZone;

        if ($zone !== null && $zone->active && $customerCell !== null && ! $zone->covers($customerCell)) {
            return false;
        }

        return true;
    }
}
