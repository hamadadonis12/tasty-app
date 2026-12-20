<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Application\Audit\AuditLogger;
use App\Models\PlusPlan;
use App\Models\User;
use App\Support\Localized;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * TastyLife Plus plans: made and changed by administrators (each change
 * audited), shown to customers in their language.
 *
 * A plan's benefits are kept as one JSON value, always read through
 * benefits() so a plan saved before a benefit existed still has a value
 * for it:
 *
 * - free_delivery: on or off; the smallest order it applies to (in francs'
 *   centimes); the cities and delivery zones it applies in (empty = all);
 *   how many free deliveries a calendar month (0 = no limit); and which fee
 *   parts are waived (the delivery fee, the small-order fee, the busy-time
 *   fee).
 * - points_multiplier_percent: earning for members; null = the points
 *   rules' Plus multiplier.
 * - other_perks: a flag for perks handled outside the app, with a line of
 *   text in each language to show members.
 */
final class PlusPlans
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{
     *     free_delivery: array{enabled: bool, min_order_minor: int, city_ids: list<string>, zone_ids: list<string>, max_per_month: int, waive: array{delivery: bool, small_order: bool, busy: bool}},
     *     points_multiplier_percent: ?int,
     *     other_perks: bool,
     *     perks_en: ?string,
     *     perks_fr: ?string
     * }
     */
    public static function benefits(PlusPlan $plan): array
    {
        $raw = (array) ($plan->getAttribute('benefits') ?? []);
        $free = (array) ($raw['free_delivery'] ?? []);
        $waive = (array) ($free['waive'] ?? []);
        $multiplier = $raw['points_multiplier_percent'] ?? null;

        return [
            'free_delivery' => [
                'enabled' => (bool) ($free['enabled'] ?? false),
                'min_order_minor' => max(0, (int) ($free['min_order_minor'] ?? 0)),
                'city_ids' => array_values(array_map('strval', (array) ($free['city_ids'] ?? []))),
                'zone_ids' => array_values(array_map('strval', (array) ($free['zone_ids'] ?? []))),
                'max_per_month' => max(0, (int) ($free['max_per_month'] ?? 0)),
                'waive' => [
                    'delivery' => (bool) ($waive['delivery'] ?? true),
                    'small_order' => (bool) ($waive['small_order'] ?? false),
                    'busy' => (bool) ($waive['busy'] ?? false),
                ],
            ],
            'points_multiplier_percent' => $multiplier === null ? null : max(100, (int) $multiplier),
            'other_perks' => (bool) ($raw['other_perks'] ?? false),
            'perks_en' => isset($raw['perks_en']) && $raw['perks_en'] !== '' ? (string) $raw['perks_en'] : null,
            'perks_fr' => isset($raw['perks_fr']) && $raw['perks_fr'] !== '' ? (string) $raw['perks_fr'] : null,
        ];
    }

    /** @return Collection<int, PlusPlan> */
    public function active(): Collection
    {
        return PlusPlan::query()->where('active', true)->orderBy('sort')->orderBy('price_minor')->get();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, User $actor): PlusPlan
    {
        return DB::transaction(function () use ($input, $actor): PlusPlan {
            $plan = PlusPlan::query()->create($this->attributes($input) + ['updated_by' => $actor->id]);
            $this->audit->record('plus_plan.created', $plan, $actor, null, null, $plan->only(['code', 'price_minor', 'currency', 'period_days', 'benefits', 'active']));

            return $plan;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(PlusPlan $plan, array $input, User $actor): PlusPlan
    {
        return DB::transaction(function () use ($plan, $input, $actor): PlusPlan {
            $changes = $this->attributes($input, $plan);
            $before = $plan->only(array_keys($changes));
            $plan->forceFill($changes + ['updated_by' => $actor->id])->save();
            $this->audit->record('plus_plan.updated', $plan, $actor, null, $before, $changes);

            return $plan;
        });
    }

    /**
     * What a customer sees of a plan, in their language.
     *
     * @return array<string, mixed>
     */
    public function forCustomer(PlusPlan $plan, int $programmeMultiplier): array
    {
        $benefits = self::benefits($plan);
        $free = $benefits['free_delivery'];

        return [
            'id' => $plan->public_id,
            'code' => $plan->code,
            'name' => Localized::pick($plan, 'name'),
            'description' => Localized::pick($plan, 'description'),
            'price_minor' => $plan->price_minor,
            'currency' => $plan->currency,
            'period_days' => $plan->period_days,
            'benefits' => [
                'free_delivery' => $free['enabled'],
                'free_delivery_min_order_minor' => $free['enabled'] ? $free['min_order_minor'] : null,
                'free_deliveries_per_month' => $free['enabled'] && $free['max_per_month'] > 0 ? $free['max_per_month'] : null,
                'free_delivery_limited_area' => $free['enabled'] && ($free['city_ids'] !== [] || $free['zone_ids'] !== []),
                'waives' => array_keys(array_filter($free['waive'])),
                'points_multiplier_percent' => $benefits['points_multiplier_percent'] ?? $programmeMultiplier,
                'other_perks' => $benefits['other_perks']
                    ? (in_array(app()->getLocale(), ['fr', 'ln', 'sw', 'lua', 'kg'], true) ? ($benefits['perks_fr'] ?? $benefits['perks_en']) : ($benefits['perks_en'] ?? $benefits['perks_fr']))
                    : null,
            ],
        ];
    }

    /**
     * What the console sees of a plan.
     *
     * @return array<string, mixed>
     */
    public function forAdmin(PlusPlan $plan): array
    {
        return [
            'id' => $plan->public_id,
            'code' => $plan->code,
            'name_en' => $plan->getAttribute('name_en'),
            'name_fr' => $plan->getAttribute('name_fr'),
            'description_en' => $plan->getAttribute('description_en'),
            'description_fr' => $plan->getAttribute('description_fr'),
            ...Localized::present($plan, ['name', 'description']),
            'price_minor' => $plan->price_minor,
            'currency' => $plan->currency,
            'period_days' => $plan->period_days,
            'benefits' => self::benefits($plan),
            'active' => $plan->active,
            'sort' => (int) $plan->getAttribute('sort'),
            'live_members' => (int) DB::table('plus_subscriptions')->where('plus_plan_id', $plan->id)->where('status', 'active')->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function attributes(array $input, ?PlusPlan $plan = null): array
    {
        $out = [];
        foreach (['code', 'name_en', 'name_fr', 'description_en', 'description_fr', 'price_minor', 'currency', 'period_days', 'active', 'sort'] as $key) {
            if (array_key_exists($key, $input)) {
                $out[$key] = $input[$key];
            }
        }
        $out += Localized::values($input, ['name', 'description']);

        if (array_key_exists('benefits', $input)) {
            $current = $plan === null ? [] : (array) ($plan->getAttribute('benefits') ?? []);
            $merged = array_replace_recursive($current, (array) $input['benefits']);
            // Lists are replaced whole, never merged by position.
            foreach (['city_ids', 'zone_ids'] as $list) {
                if (isset($input['benefits']['free_delivery'][$list])) {
                    $merged['free_delivery'][$list] = array_values((array) $input['benefits']['free_delivery'][$list]);
                }
            }
            $holder = new PlusPlan(['benefits' => $merged]);
            $out['benefits'] = self::benefits($holder);
        } elseif ($plan === null) {
            $out['benefits'] = self::benefits(new PlusPlan(['benefits' => []]));
        }

        return $out;
    }
}
