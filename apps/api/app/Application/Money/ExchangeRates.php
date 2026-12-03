<?php

declare(strict_types=1);

namespace App\Application\Money;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\ExchangeRate;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Converting between currencies, explicitly and on the record (audit G-122).
 *
 * There is no rate feed: administrators type rates in, and each one is kept
 * for ever (the table refuses updates). A conversion uses the rate in force
 * at the moment it is about, so a report run next year converts last March's
 * money at last March's rate.
 *
 * A pair entered one way is used both ways: "1 USD = 2850 CDF" also answers
 * CDF to USD, as its inverse. Results are rounded half-up to whole minor
 * units, which is the only rounding there is.
 */
final class ExchangeRates
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * How many units of $to one unit of $from is worth at $at, or null when
     * nobody has entered a rate for the pair.
     */
    public function rateFor(Currency $from, Currency $to, ?CarbonInterface $at = null): ?BigDecimal
    {
        if ($from === $to) {
            return BigDecimal::one();
        }

        $at ??= now();

        $latest = ExchangeRate::query()
            ->where(fn ($q) => $q
                ->where(fn ($d) => $d->where('base_currency', $from->value)->where('quote_currency', $to->value))
                ->orWhere(fn ($i) => $i->where('base_currency', $to->value)->where('quote_currency', $from->value)))
            ->where('effective_at', '<=', $at)
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->first();

        if ($latest === null) {
            return null;
        }

        $rate = BigDecimal::of((string) $latest->getAttribute('rate'));

        return $latest->getAttribute('base_currency') === $from->value
            ? $rate
            : BigDecimal::one()->dividedBy($rate, 12, RoundingMode::HALF_UP);
    }

    /**
     * $money in $to, using the rate in force at $at.
     *
     * Refuses rather than guesses when no rate exists: a missing rate is an
     * administrator's job to fix, not a number to make up.
     */
    public function convert(Money $money, Currency $to, ?CarbonInterface $at = null): Money
    {
        if ($money->currency === $to) {
            return $money;
        }

        $rate = $this->rateFor($money->currency, $to, $at);

        if ($rate === null) {
            throw DomainException::of(ErrorCode::ExchangeRateMissing, [
                'from' => $money->currency->value,
                'to' => $to->value,
            ]);
        }

        $converted = BigDecimal::of($money->minor)->multipliedBy($rate)->toScale(0, RoundingMode::HALF_UP);

        return Money::of($converted->toInt(), $to);
    }

    /**
     * Record a new rate. Never changes an old one.
     */
    public function record(Currency $base, Currency $quote, string $rate, CarbonInterface $effectiveAt, User $actor, ?string $note = null): ExchangeRate
    {
        if ($base === $quote) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'quote_currency' => [__('Choose two different currencies.')],
            ]);
        }

        if (BigDecimal::of($rate)->isLessThanOrEqualTo(0)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'rate' => [__('The rate must be more than zero.')],
            ]);
        }

        return DB::transaction(function () use ($base, $quote, $rate, $effectiveAt, $actor, $note): ExchangeRate {
            $row = ExchangeRate::create([
                'base_currency' => $base->value,
                'quote_currency' => $quote->value,
                'rate' => $rate,
                'effective_at' => $effectiveAt,
                'created_by' => $actor->id,
                'note' => $note,
                'created_at' => now(),
            ]);

            $this->audit->record('exchange_rate.recorded', $row, $actor, $note, after: [
                'pair' => $base->value.'/'.$quote->value,
                'rate' => $rate,
                'effective_at' => $effectiveAt->toIso8601String(),
            ]);

            return $row;
        });
    }
}
