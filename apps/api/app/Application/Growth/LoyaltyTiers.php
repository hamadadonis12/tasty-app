<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\LoyaltyTier;

/**
 * Loyalty tiers over the points ledger (audit G-127).
 *
 * A customer's tier is decided by the points they earned - from delivered
 * orders and referrals - in the last twelve months. Spending points never
 * lowers a tier, and nothing is stored that could drift from the ledger: the
 * tier is worked out from it each time.
 */
final class LoyaltyTiers
{
    /** The window over which earned points count towards a tier. */
    private const WINDOW_DAYS = 365;

    /** Used when the table is empty, so earning never breaks. */
    private const FALLBACK = ['code' => 'bronze', 'name' => 'Bronze', 'min_points' => 0, 'earn_multiplier_percent' => 100];

    public function earnedInWindow(Customer $customer): int
    {
        return (int) LoyaltyEntry::where('customer_id', $customer->id)
            ->whereIn('reason', ['earned', 'referral', 'bonus'])
            ->where('points', '>', 0)
            ->where('occurred_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->sum('points');
    }

    /**
     * @return array{code: string, name: string, min_points: int, earn_multiplier_percent: int}
     */
    public function tierFor(Customer $customer): array
    {
        $earned = $this->earnedInWindow($customer);

        $tier = LoyaltyTier::where('min_points', '<=', $earned)->orderByDesc('min_points')->first();

        return $tier === null ? self::FALLBACK : $this->present($tier);
    }

    /**
     * The next tier up and the points still needed, or null at the top.
     *
     * @return array{code: string, name: string, min_points: int, earn_multiplier_percent: int, points_needed: int}|null
     */
    public function nextTierFor(Customer $customer): ?array
    {
        $earned = $this->earnedInWindow($customer);
        $next = LoyaltyTier::where('min_points', '>', $earned)->orderBy('min_points')->first();

        return $next === null ? null : $this->present($next) + ['points_needed' => (int) $next->getAttribute('min_points') - $earned];
    }

    /**
     * @return array{code: string, name: string, min_points: int, earn_multiplier_percent: int}
     */
    public function present(LoyaltyTier $tier): array
    {
        return [
            'code' => (string) $tier->getAttribute('code'),
            // Administrator-written in both languages; chosen at display time.
            'name' => (string) $tier->getAttribute(app()->getLocale() === 'fr' ? 'name_fr' : 'name_en'),
            'min_points' => (int) $tier->getAttribute('min_points'),
            'earn_multiplier_percent' => (int) $tier->getAttribute('earn_multiplier_percent'),
        ];
    }
}
