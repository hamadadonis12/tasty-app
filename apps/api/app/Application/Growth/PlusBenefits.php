<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Application\Money\ExchangeRates;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Money;
use App\Events\OrderCancelled;
use App\Models\PlusPlan;
use App\Models\PlusSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What TastyLife Plus gives at checkout and on delivery
 * (docs/ops/tastylife-plus.md), asked by Ordering - which may call this
 * module - with plain values, never its own models.
 *
 * Free delivery waives the fee parts the plan chose (the delivery fee, the
 * small-order fee, the busy-time fee) when the order is a delivery, the
 * food is at least the plan's minimum, the restaurant is in one of the
 * plan's cities and zones (all, when none are chosen) and the month's free
 * deliveries are not used up. TastyLife pays for it, never the restaurant:
 * the order keeps its fees and the waiver is a discount of its own
 * (orders.plus_discount_centimes). Each use is recorded with the order, and
 * a cancelled order gives its use back.
 */
final class PlusBenefits
{
    /** Months are counted on Kinshasa's calendar. */
    private const TIMEZONE = 'Africa/Kinshasa';

    public function __construct(
        private readonly PlusMembership $membership,
        private readonly LoyaltyProgramme $programme,
    ) {}

    /**
     * The free delivery for a basket.
     *
     * $fees are what is still to pay of each part after the restaurant's own
     * offer. For somebody who is not a member (or a guest) the answer says
     * what the cheapest plan with free delivery would have saved, so
     * checkout can show it.
     *
     * @param  array{delivery: int, small_order: int, busy: int}  $fees
     * @return array{
     *     member: bool,
     *     subscription_id: ?int,
     *     applies: bool,
     *     reason: ?string,
     *     amount_minor: int,
     *     parts: array{delivery: int, small_order: int, busy: int},
     *     free_deliveries_left: ?int,
     *     would_save_minor: int
     * }
     */
    public function forCheckout(?int $customerId, ?string $cityId, ?string $zoneId, int $foodMinor, string $currency, bool $pickup, array $fees, ?Carbon $at = null): array
    {
        $none = ['delivery' => 0, 'small_order' => 0, 'busy' => 0];
        $sub = $customerId === null ? null : $this->membership->current($customerId, $at);

        if ($sub === null) {
            return [
                'member' => false,
                'subscription_id' => null,
                'applies' => false,
                'reason' => 'not_member',
                'amount_minor' => 0,
                'parts' => $none,
                'free_deliveries_left' => null,
                'would_save_minor' => $pickup ? 0 : $this->wouldSave($cityId, $zoneId, $foodMinor, $currency, $fees),
            ];
        }

        $plan = PlusPlan::query()->find($sub->plus_plan_id);
        $rules = $plan === null ? null : PlusPlans::benefits($plan)['free_delivery'];
        $left = $rules === null || $rules['max_per_month'] === 0 ? null : max(0, $rules['max_per_month'] - $this->usedThisMonth((int) $customerId, $at));

        $reason = match (true) {
            $rules === null || ! $rules['enabled'] => 'not_in_plan',
            $pickup => 'pickup',
            ! $this->inArea($rules, $cityId, $zoneId) => 'not_in_area',
            ! $this->meetsMinimum($rules['min_order_minor'], $foodMinor, $currency) => 'below_minimum',
            $left === 0 => 'monthly_limit',
            default => null,
        };

        $parts = $reason === null ? $this->waived($rules['waive'], $fees) : $none;
        $amount = array_sum($parts);

        return [
            'member' => true,
            'subscription_id' => (int) $sub->id,
            'applies' => $reason === null && $amount > 0,
            'reason' => $reason ?? ($amount > 0 ? null : 'no_fee'),
            'amount_minor' => $amount,
            'parts' => $parts,
            'free_deliveries_left' => $left,
            'would_save_minor' => 0,
        ];
    }

    /**
     * Record a free delivery with its order, under the customer's lock the
     * placement holds. The month's limit is counted again here, so two
     * orders at once cannot both take the last free delivery.
     */
    public function recordUse(int $subscriptionId, int $customerId, int $orderId, int $amountMinor, string $currency): bool
    {
        $plan = PlusPlan::query()->whereKey(PlusSubscription::query()->whereKey($subscriptionId)->value('plus_plan_id'))->first();
        $max = $plan === null ? 0 : PlusPlans::benefits($plan)['free_delivery']['max_per_month'];

        if ($max > 0 && $this->usedThisMonth($customerId) >= $max) {
            return false;
        }

        DB::table('plus_benefit_uses')->insert([
            'plus_subscription_id' => $subscriptionId,
            'customer_id' => $customerId,
            'order_id' => $orderId,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'used_at' => now(),
        ]);

        return true;
    }

    /** A cancelled order gives back its free delivery and its voucher. */
    public function onOrderCancelled(OrderCancelled $event): void
    {
        DB::table('plus_benefit_uses')->where('order_id', $event->orderId)->whereNull('released_at')->update(['released_at' => now()]);
        app(RewardVouchers::class)->giveBack($event->orderId);
    }

    /** Free deliveries used this calendar month (Kinshasa time). */
    public function usedThisMonth(int $customerId, ?Carbon $at = null): int
    {
        $local = CarbonImmutable::instance($at ?? Carbon::now())->setTimezone(self::TIMEZONE);

        return DB::table('plus_benefit_uses')
            ->where('customer_id', $customerId)
            ->whereNull('released_at')
            ->where('used_at', '>=', $local->startOfMonth()->utc())
            ->where('used_at', '<', $local->startOfMonth()->addMonth()->utc())
            ->count();
    }

    /**
     * The points multiplier, in percent, for an order placed at this
     * moment: 100 for a customer who was not a member then.
     */
    public function pointsMultiplierFor(int $customerId, \DateTimeInterface $at): int
    {
        $sub = $this->membership->current($customerId, Carbon::instance($at));
        if ($sub === null) {
            return 100;
        }

        $plan = PlusPlan::query()->find($sub->plus_plan_id);
        $own = $plan === null ? null : PlusPlans::benefits($plan)['points_multiplier_percent'];

        return $own ?? $this->programme->rules()['plus_multiplier_percent'];
    }

    /**
     * @param  array{delivery: bool, small_order: bool, busy: bool}  $waive
     * @param  array{delivery: int, small_order: int, busy: int}  $fees
     * @return array{delivery: int, small_order: int, busy: int}
     */
    private function waived(array $waive, array $fees): array
    {
        return [
            'delivery' => $waive['delivery'] ? max(0, $fees['delivery']) : 0,
            'small_order' => $waive['small_order'] ? max(0, $fees['small_order']) : 0,
            'busy' => $waive['busy'] ? max(0, $fees['busy']) : 0,
        ];
    }

    /** @param  array{city_ids: list<string>, zone_ids: list<string>}  $rules */
    private function inArea(array $rules, ?string $cityId, ?string $zoneId): bool
    {
        if ($rules['city_ids'] !== [] && ! in_array((string) $cityId, $rules['city_ids'], true)) {
            return false;
        }

        return $rules['zone_ids'] === [] || in_array((string) $zoneId, $rules['zone_ids'], true);
    }

    /** The plan's minimum is in francs; a dollar order is converted first. */
    private function meetsMinimum(int $minimumCentimes, int $foodMinor, string $currency): bool
    {
        if ($minimumCentimes <= 0) {
            return true;
        }

        if ($currency === Currency::CDF->value) {
            return $foodMinor >= $minimumCentimes;
        }

        $rates = app(ExchangeRates::class);
        if ($rates->rateFor(Currency::from($currency), Currency::CDF, CarbonImmutable::now()) === null) {
            return false;
        }

        return $rates->convert(Money::of($foodMinor, Currency::from($currency)), Currency::CDF)->minor >= $minimumCentimes;
    }

    /** @param  array{delivery: int, small_order: int, busy: int}  $fees */
    private function wouldSave(?string $cityId, ?string $zoneId, int $foodMinor, string $currency, array $fees): int
    {
        $best = 0;
        foreach (PlusPlan::query()->where('active', true)->get() as $plan) {
            $rules = PlusPlans::benefits($plan)['free_delivery'];
            if (! $rules['enabled'] || ! $this->inArea($rules, $cityId, $zoneId) || ! $this->meetsMinimum($rules['min_order_minor'], $foodMinor, $currency)) {
                continue;
            }

            $best = max($best, array_sum($this->waived($rules['waive'], $fees)));
        }

        return $best;
    }
}
