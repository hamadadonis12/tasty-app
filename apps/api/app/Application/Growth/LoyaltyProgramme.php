<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Application\Settings\PlatformSettings;
use App\Models\User;

/**
 * The points rules administrators set (TastyLife Plus package): how many
 * points an order earns, what a point is worth, the Plus multiplier, when
 * points expire, what they can buy and the limits.
 *
 * Kept with the other console settings (platform_settings, key "loyalty"),
 * laid over the defaults in config/growth.php, and every save is in the
 * audit trail with what it was before (PlatformSettings). The tiers keep
 * their own table (LoyaltyTiers); the console shows both on one page.
 */
final class LoyaltyProgramme
{
    public const KEY = 'loyalty';

    public function __construct(private readonly PlatformSettings $settings) {}

    /**
     * @return array{
     *     enabled: bool,
     *     points_per_1000_fc: int,
     *     point_value_centimes: int,
     *     plus_multiplier_percent: int,
     *     expiry_months: int,
     *     expiry_warning_days: int,
     *     caps: array{max_points_per_order: int, max_share_of_food_percent: int, max_earned_per_order: int},
     *     redeem: array{quick_points: list<int>, free_delivery_voucher: array{enabled: bool, points: int, valid_days: int}},
     *     challenge: array{enabled: bool, milestones: list<array{orders: int, points: int}>},
     *     on_time: array{enabled: bool, late_minutes: int, points: int}
     * }
     */
    public function rules(): array
    {
        $raw = $this->settings->get(self::KEY, $this->defaults());
        $caps = (array) ($raw['caps'] ?? []);
        $redeem = (array) ($raw['redeem'] ?? []);
        $voucher = (array) ($redeem['free_delivery_voucher'] ?? []);
        // Saved as "500,1000,2500" (see save()); the default is a list.
        $quick = $redeem['quick_points'] ?? [];
        $quick = is_string($quick) ? explode(',', $quick) : (array) $quick;
        $challenge = (array) ($raw['challenge'] ?? []);
        $onTime = (array) ($raw['on_time'] ?? []);

        return [
            'enabled' => (bool) ($raw['enabled'] ?? true),
            'points_per_1000_fc' => max(0, (int) ($raw['points_per_1000_fc'] ?? 10)),
            'point_value_centimes' => max(1, (int) ($raw['point_value_centimes'] ?? 100)),
            'plus_multiplier_percent' => max(100, (int) ($raw['plus_multiplier_percent'] ?? 100)),
            'expiry_months' => max(0, (int) ($raw['expiry_months'] ?? 0)),
            'expiry_warning_days' => max(1, (int) ($raw['expiry_warning_days'] ?? 30)),
            'caps' => [
                'max_points_per_order' => max(0, (int) ($caps['max_points_per_order'] ?? 0)),
                'max_share_of_food_percent' => min(100, max(1, (int) ($caps['max_share_of_food_percent'] ?? 100))),
                'max_earned_per_order' => max(0, (int) ($caps['max_earned_per_order'] ?? 0)),
            ],
            'redeem' => [
                'quick_points' => array_values(array_unique(array_filter(array_map('intval', $quick), fn (int $p): bool => $p > 0))),
                'free_delivery_voucher' => [
                    'enabled' => (bool) ($voucher['enabled'] ?? false),
                    'points' => max(1, (int) ($voucher['points'] ?? 1500)),
                    'valid_days' => max(1, (int) ($voucher['valid_days'] ?? 30)),
                ],
            ],
            'challenge' => [
                'enabled' => (bool) ($challenge['enabled'] ?? false),
                'milestones' => self::milestones($challenge['milestones'] ?? ''),
            ],
            'on_time' => [
                'enabled' => (bool) ($onTime['enabled'] ?? false),
                'late_minutes' => max(1, (int) ($onTime['late_minutes'] ?? 15)),
                'points' => max(1, (int) ($onTime['points'] ?? 200)),
            ],
        ];
    }

    /**
     * "5:200,10:500" (or a list of {orders, points}) as milestones, fewest
     * orders first, one per order count, only positive numbers.
     *
     * @return list<array{orders: int, points: int}>
     */
    public static function milestones(mixed $raw): array
    {
        $pairs = [];
        $items = is_string($raw) ? array_filter(explode(',', $raw)) : (array) $raw;
        foreach ($items as $item) {
            if (is_string($item) && str_contains($item, ':')) {
                [$orders, $points] = array_map('intval', explode(':', $item, 2));
            } elseif (is_array($item)) {
                $orders = (int) ($item['orders'] ?? 0);
                $points = (int) ($item['points'] ?? 0);
            } else {
                continue;
            }
            if ($orders > 0 && $points > 0) {
                $pairs[$orders] = ['orders' => $orders, 'points' => $points];
            }
        }
        ksort($pairs);

        return array_values($pairs);
    }

    /**
     * Save a change; only the keys given change. Audited by PlatformSettings.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function save(array $changes, User $actor): array
    {
        // The quick choices are a list, kept as one string so a shorter list
        // replaces the old one instead of being merged into it by position.
        if (isset($changes['redeem']['quick_points']) && is_array($changes['redeem']['quick_points'])) {
            $changes['redeem']['quick_points'] = implode(',', array_map('intval', $changes['redeem']['quick_points']));
        }

        // The milestones too: a shorter list replaces the old one.
        if (isset($changes['challenge']['milestones']) && is_array($changes['challenge']['milestones'])) {
            $changes['challenge']['milestones'] = implode(',', array_map(
                fn (array $m): string => $m['orders'].':'.$m['points'],
                self::milestones($changes['challenge']['milestones']),
            ));
        }

        $this->settings->put(self::KEY, $this->defaults(), $changes, $actor);

        return $this->rules();
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return (array) config('growth.loyalty');
    }
}
