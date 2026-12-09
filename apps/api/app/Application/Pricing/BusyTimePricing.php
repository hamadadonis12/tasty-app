<?php

declare(strict_types=1);

namespace App\Application\Pricing;

use App\Application\Cities\CityDemand;
use App\Application\Money\ExchangeRates;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Money;
use App\Models\Branch;
use App\Models\BusyFeeRule;
use App\Models\City;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The busy-time delivery fee (tracker G-124, #59).
 *
 * At peak hours, or when more orders are waiting for a driver than there are
 * drivers to carry them, a delivery costs a little more. The extra is its own
 * line on the bill ("Busy-time delivery fee"), shown at checkout and held by
 * the locked quote like every other fee, so the customer always sees it
 * before ordering and is charged exactly what they saw. Part of it can go to
 * the driver who carries the order.
 *
 * Rules never stack: when several apply, the customer pays the highest one.
 * A pickup has no delivery and so never pays it.
 */
final class BusyTimePricing
{
    public const SCHEDULE = 'schedule';

    public const DEMAND = 'demand';

    public function __construct(
        private readonly CityDemand $demand,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * The surcharge for a delivery from this branch, on top of $deliveryFee.
     *
     * @return array{busy_fee_centimes: int, driver_share_centimes: int, rule_id: ?string, reason: ?string}
     */
    public function surcharge(Branch $branch, int $deliveryFeeCentimes, Currency $currency, ?CarbonInterface $at = null): array
    {
        $none = ['busy_fee_centimes' => 0, 'driver_share_centimes' => 0, 'rule_id' => null, 'reason' => null];

        if ($deliveryFeeCentimes <= 0) {
            return $none;
        }

        $cityId = $branch->getAttribute('city_id');
        $city = $cityId === null ? null : City::query()->find($cityId);

        $rules = BusyFeeRule::query()
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('city_id')->when($cityId !== null, fn ($q) => $q->orWhere('city_id', $cityId)))
            ->orderBy('id')
            ->get();

        if ($rules->isEmpty()) {
            return $none;
        }

        $demand = $cityId === null ? null : $this->demand->latest((int) $cityId);
        $best = $none;

        foreach ($rules as $rule) {
            $reason = self::reasonFor($rule, $at ?? now(), $city, $demand);

            if ($reason === null) {
                continue;
            }

            $amount = $this->amountFor($rule, $deliveryFeeCentimes, $currency);

            if ($amount > $best['busy_fee_centimes']) {
                $best = [
                    'busy_fee_centimes' => $amount,
                    'driver_share_centimes' => self::shareOf($amount, (int) ($rule->getAttribute('driver_share_basis_points') ?? 0)),
                    'rule_id' => $rule->public_id,
                    'reason' => $reason,
                ];
            }
        }

        return $best;
    }

    /**
     * Why a rule applies now - a fixed period first, then demand - or null.
     *
     * @param  array{waiting: int, online: int}|null  $demand
     */
    public static function reasonFor(BusyFeeRule $rule, CarbonInterface $at, ?City $city, ?array $demand): ?string
    {
        if (self::inPeriod($rule, $at, $city)) {
            return self::SCHEDULE;
        }

        if (self::demandIsHigh($rule, $demand)) {
            return self::DEMAND;
        }

        return null;
    }

    /** Whether $at falls in the rule's days and window, in the city's own time. */
    public static function inPeriod(BusyFeeRule $rule, CarbonInterface $at, ?City $city): bool
    {
        $days = $rule->days;

        if ($days === null || $days === [] || $rule->starts_at === null || $rule->ends_at === null) {
            return false;
        }

        $timezone = (string) ($city?->getAttribute('timezone') ?: config('app.timezone', 'UTC'));
        $local = Carbon::instance($at)->setTimezone($timezone);
        $weekday = $local->dayOfWeekIso - 1; // 0 = Monday, as for opening hours
        $time = $local->format('H:i:s');
        $start = self::time($rule->starts_at);
        $end = self::time($rule->ends_at);
        $days = array_map('intval', $days);

        if ($start <= $end) {
            return in_array($weekday, $days, true) && $time >= $start && $time < $end;
        }

        // Past midnight (22:00 - 02:00): the evening belongs to its own day,
        // the small hours to the day before.
        if ($time >= $start) {
            return in_array($weekday, $days, true);
        }

        return $time < $end && in_array(($weekday + 6) % 7, $days, true);
    }

    /** @param  array{waiting: int, online: int}|null  $demand */
    public static function demandIsHigh(BusyFeeRule $rule, ?array $demand): bool
    {
        if ($rule->demand_ratio_basis_points === null || $demand === null) {
            return false;
        }

        if ($demand['waiting'] < max(1, (int) ($rule->getAttribute('demand_min_waiting') ?? 3))) {
            return false;
        }

        // No driver online at all, with orders waiting, is as busy as it gets.
        if ($demand['online'] === 0) {
            return true;
        }

        return $rule->demand_ratio_basis_points * $demand['online'] <= $demand['waiting'] * 10000;
    }

    /** The surcharge a rule sets on this delivery fee, in the order's currency, capped. */
    public function amountFor(BusyFeeRule $rule, int $deliveryFeeCentimes, Currency $currency): int
    {
        $from = (string) ($rule->getAttribute('currency') ?? 'CDF');

        $amount = $rule->surcharge_type === BusyFeeRule::PERCENT
            ? (int) round($deliveryFeeCentimes * $rule->surcharge_value / 10000)
            : $this->in($rule->surcharge_value, $from, $currency);

        if ($rule->max_surcharge_centimes !== null) {
            $amount = min($amount, $this->in($rule->max_surcharge_centimes, $from, $currency));
        }

        return max(0, $amount);
    }

    public static function shareOf(int $amount, int $basisPoints): int
    {
        return (int) min($amount, max(0, intdiv($amount * max(0, min(10000, $basisPoints)), 10000)));
    }

    private function in(int $minor, string $from, Currency $to): int
    {
        if ($minor === 0 || $from === $to->value) {
            return $minor;
        }

        return $this->rates->convert(Money::of($minor, $from), $to)->minor;
    }

    private static function time(string $value): string
    {
        // "22:00" and "22:00:00" compare the same way.
        return strlen($value) === 5 ? $value.':00' : substr($value, 0, 8);
    }
}
