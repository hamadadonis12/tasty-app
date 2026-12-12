<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;

/**
 * The rules a customer segment is built from (close-out: marketing and push).
 *
 * Every rule is optional; a customer must match all the rules that are set.
 * Lists match any of their values ("Kinshasa or Goma").
 *
 * - city_ids: ordered from a restaurant in one of these cities in the last
 *   180 days (customers have no home city of their own; the same rule as
 *   broadcasts).
 * - zone_ids: has a saved address inside one of these delivery zones.
 * - last_order_after / last_order_before: the date of their latest order.
 * - min_orders / max_orders: delivered orders, ever.
 * - spend_min / spend_max with spend_currency: what their delivered orders
 *   in that currency came to, in minor units (centimes, cents).
 * - cuisine_ids: ordered from a restaurant serving one of these cuisines in
 *   the last 180 days.
 * - languages: the language of their phone's app (en, fr, ln, sw).
 * - platforms: ios, android, huawei.
 * - never_ordered: true for customers who never placed an order.
 * - lapsed_days: ordered before, but not in the last N days.
 * - tiers: loyalty tier codes (bronze, silver, gold), from the points earned
 *   in the last year, as the app shows them.
 */
final class SegmentRules
{
    public const LANGUAGES = ['en', 'fr', 'ln', 'sw'];

    public const PLATFORMS = ['ios', 'android', 'huawei'];

    /** @return array<string, array<int, string>> Laravel validation, under "rules." */
    public static function validation(string $prefix = 'rules'): array
    {
        return [
            $prefix => ['nullable', 'array'],
            "{$prefix}.city_ids" => ['nullable', 'array', 'max:50'],
            "{$prefix}.city_ids.*" => ['uuid'],
            "{$prefix}.zone_ids" => ['nullable', 'array', 'max:50'],
            "{$prefix}.zone_ids.*" => ['uuid'],
            "{$prefix}.last_order_after" => ['nullable', 'date_format:Y-m-d'],
            "{$prefix}.last_order_before" => ['nullable', 'date_format:Y-m-d'],
            "{$prefix}.min_orders" => ['nullable', 'integer', 'min:0', 'max:100000'],
            "{$prefix}.max_orders" => ['nullable', 'integer', 'min:0', 'max:100000'],
            "{$prefix}.spend_min" => ['nullable', 'integer', 'min:0'],
            "{$prefix}.spend_max" => ['nullable', 'integer', 'min:0'],
            "{$prefix}.spend_currency" => ['nullable', 'string', 'in:CDF,USD'],
            "{$prefix}.cuisine_ids" => ['nullable', 'array', 'max:50'],
            "{$prefix}.cuisine_ids.*" => ['uuid'],
            "{$prefix}.languages" => ['nullable', 'array'],
            "{$prefix}.languages.*" => ['string', 'in:'.implode(',', self::LANGUAGES)],
            "{$prefix}.platforms" => ['nullable', 'array'],
            "{$prefix}.platforms.*" => ['string', 'in:'.implode(',', self::PLATFORMS)],
            "{$prefix}.never_ordered" => ['nullable', 'boolean'],
            "{$prefix}.lapsed_days" => ['nullable', 'integer', 'min:1', 'max:3650'],
            "{$prefix}.tiers" => ['nullable', 'array'],
            "{$prefix}.tiers.*" => ['string', 'max:40'],
        ];
    }

    /**
     * Drops empty rules, fixes types, and refuses combinations that can
     * match nobody (so a segment that would always be empty is not saved by
     * mistake).
     *
     * @param  array<string, mixed>|null  $rules
     * @return array<string, mixed>
     */
    public static function normalise(?array $rules): array
    {
        $rules ??= [];
        $out = [];

        foreach (['city_ids', 'zone_ids', 'cuisine_ids', 'languages', 'platforms', 'tiers'] as $list) {
            $values = array_values(array_unique(array_filter(array_map('strval', (array) ($rules[$list] ?? [])), fn (string $v): bool => $v !== '')));
            sort($values);
            if ($values !== []) {
                $out[$list] = $values;
            }
        }

        foreach (['last_order_after', 'last_order_before'] as $date) {
            if (is_string($rules[$date] ?? null) && $rules[$date] !== '') {
                $out[$date] = $rules[$date];
            }
        }

        foreach (['min_orders', 'max_orders', 'spend_min', 'spend_max', 'lapsed_days'] as $number) {
            if (isset($rules[$number]) && $rules[$number] !== '' && $rules[$number] !== null) {
                $out[$number] = (int) $rules[$number];
            }
        }

        if (isset($out['spend_min']) || isset($out['spend_max'])) {
            $out['spend_currency'] = (string) ($rules['spend_currency'] ?? 'CDF');
        }

        if (filter_var($rules['never_ordered'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $out['never_ordered'] = true;
        }

        $errors = [];
        if (isset($out['min_orders'], $out['max_orders']) && $out['min_orders'] > $out['max_orders']) {
            $errors['rules.max_orders'] = [__('The most orders must not be below the fewest.')];
        }
        if (isset($out['spend_min'], $out['spend_max']) && $out['spend_min'] > $out['spend_max']) {
            $errors['rules.spend_max'] = [__('The highest spend must not be below the lowest.')];
        }
        if (isset($out['last_order_after'], $out['last_order_before']) && $out['last_order_after'] > $out['last_order_before']) {
            $errors['rules.last_order_before'] = [__('The last order dates are the wrong way round.')];
        }
        if (($out['never_ordered'] ?? false) && array_intersect_key($out, array_flip(['last_order_after', 'last_order_before', 'lapsed_days', 'city_ids', 'cuisine_ids', 'tiers'])) !== []) {
            $errors['rules.never_ordered'] = [__('"Never ordered" cannot be combined with rules about orders.')];
        }
        if (($out['never_ordered'] ?? false) && (($out['min_orders'] ?? 0) > 0 || ($out['spend_min'] ?? 0) > 0)) {
            $errors['rules.never_ordered'] = [__('"Never ordered" cannot be combined with rules about orders.')];
        }

        if ($errors !== []) {
            throw DomainException::of(ErrorCode::ValidationFailed, $errors);
        }

        ksort($out);

        return $out;
    }
}
