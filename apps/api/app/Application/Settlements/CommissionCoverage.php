<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Domain\Restaurants\CommissionInForce;
use App\Models\CommissionRule;
use Illuminate\Database\Eloquent\Builder;

/**
 * Answers Catalogue's and Reporting's question "does this restaurant have a
 * commission rule in force?" (QA S2) from Payments' own commission rules,
 * by the rule Commission::ruleAt() applies to an order placed now.
 */
final class CommissionCoverage implements CommissionInForce
{
    public function has(int $restaurantId): bool
    {
        return $this->inForce()->where('restaurant_id', $restaurantId)->exists();
    }

    public function restaurantIds(): array
    {
        return array_values(array_map('intval', $this->inForce()->distinct()->pluck('restaurant_id')->all()));
    }

    /** @return Builder<CommissionRule> */
    private function inForce(): Builder
    {
        $now = now();

        return CommissionRule::query()
            ->where('effective_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $now));
    }
}
