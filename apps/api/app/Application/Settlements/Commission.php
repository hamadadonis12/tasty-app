<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Audit\AuditLogger;
use App\Application\Money\ExchangeRates;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Commission rules and what an order owes under them (audit G-110).
 *
 * A rule is a percentage of the food subtotal (basis points, 1500 = 15%)
 * and/or a fixed amount per order, from a date. Adding a rule closes the one
 * before it, so at any moment a restaurant has at most one rule in force and
 * old orders keep the rule that applied when they were placed.
 */
final class Commission
{
    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly AuditLogger $audit,
    ) {}

    public function ruleAt(int $restaurantId, CarbonInterface $at): ?CommissionRule
    {
        return CommissionRule::where('restaurant_id', $restaurantId)
            ->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * What TastyLife keeps from one order, in the order's currency.
     */
    public function forOrder(Order $order, int $restaurantId): int
    {
        $at = CarbonImmutable::instance($order->placed_at ?? $order->created_at ?? now());
        $rule = $this->ruleAt($restaurantId, $at);

        if ($rule === null) {
            return 0;
        }

        $currency = Currency::from((string) ($order->currency ?? 'CDF'));
        $percent = intdiv((int) $order->subtotal_centimes * (int) $rule->getAttribute('percent_bps') + 5000, 10000);
        $fixed = (int) $rule->getAttribute('fixed_minor');

        if ($fixed > 0) {
            // A fixed fee in another currency is converted explicitly, at
            // the rate on the day of the order (audit G-122).
            $fixed = $this->rates->convert(Money::of($fixed, (string) $rule->getAttribute('currency')), $currency, $at)->minor;
        }

        // Never more than the food itself.
        return min((int) $order->subtotal_centimes, $percent + $fixed);
    }

    /**
     * A new rule from a date. The rule in force then is closed at that date;
     * a rule that would start inside an already-closed period is refused.
     */
    public function addRule(Restaurant $restaurant, int $percentBps, int $fixedMinor, string $currency, CarbonInterface $from, User $actor, ?string $note = null): CommissionRule
    {
        if ($percentBps === 0 && $fixedMinor === 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'percent_bps' => [__('Set a percentage, a fixed amount, or both.')],
            ]);
        }

        return DB::transaction(function () use ($restaurant, $percentBps, $fixedMinor, $currency, $from, $actor, $note): CommissionRule {
            DB::table('restaurants')->where('id', $restaurant->id)->lockForUpdate()->first();

            $later = CommissionRule::where('restaurant_id', $restaurant->id)->where('effective_from', '>=', $from)->exists();
            if ($later) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'effective_from' => [__('A later rule already exists. Choose a date after it.')],
                ]);
            }

            CommissionRule::where('restaurant_id', $restaurant->id)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $from))
                ->update(['effective_to' => $from, 'updated_at' => now()]);

            $rule = CommissionRule::create([
                'restaurant_id' => $restaurant->id,
                'percent_bps' => $percentBps,
                'fixed_minor' => $fixedMinor,
                'currency' => $currency,
                'effective_from' => $from,
                'note' => $note,
                'created_by' => $actor->id,
            ]);

            $this->audit->record('commission.rule_added', $restaurant, $actor, $note, null, [
                'percent_bps' => $percentBps, 'fixed_minor' => $fixedMinor, 'currency' => $currency,
                'effective_from' => $from->toIso8601String(),
            ]);

            return $rule;
        });
    }
}
