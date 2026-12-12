<?php

declare(strict_types=1);

namespace App\Application\Cities;

use App\Application\Money\ExchangeRates;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Money;
use App\Models\City;

/**
 * How much cash a driver may hold for TastyLife (enterprise gaps B2).
 *
 * Each city has a limit in its own currency, set in the admin console, or
 * follows the platform setting (config dispatch.cash_limit). A driver over
 * the limit is offered no cash orders until they hand cash in; from the
 * warning amount they are asked to hand it in soon.
 *
 * Kept with the cities because the limit is a city setting, and because
 * dispatch (which applies it), finance (which lists drivers over it) and the
 * driver app (which shows it) all read it: none of them may call the other.
 * It works from amounts held, never reads the cash ledger itself.
 */
final class CashLimits
{
    public const NONE = 'none';

    public const OK = 'ok';

    public const WARNING = 'warning';

    public const OVER = 'over';

    public function __construct(
        private readonly CityDirectory $cities,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * The limit and warning for a city, in its currency. Both null when no
     * limit applies.
     *
     * @return array{currency: string, limit_minor: ?int, warning_minor: ?int, limit_from_city: bool}
     */
    public function forCity(?int $cityId): array
    {
        return self::of($this->cities->find($cityId));
    }

    /** @return array{currency: string, limit_minor: ?int, warning_minor: ?int, limit_from_city: bool} */
    public static function of(City $city): array
    {
        $own = $city->getAttribute('cash_limit_minor');
        $limit = $own !== null ? (int) $own : self::platformLimit();
        $warning = $city->getAttribute('cash_warning_minor');
        $warning = $warning !== null ? (int) $warning : ($own === null ? self::platformWarning() : null);

        if ($limit === null) {
            return ['currency' => (string) $city->getAttribute('currency'), 'limit_minor' => null, 'warning_minor' => null, 'limit_from_city' => false];
        }

        if ($warning === null || $warning > $limit) {
            $percent = min(100, max(1, (int) config('dispatch.cash_limit.warning_percent', 80)));
            $warning = intdiv($limit * $percent, 100);
        }

        return [
            'currency' => (string) $city->getAttribute('currency'),
            'limit_minor' => $limit,
            'warning_minor' => max(1, $warning),
            'limit_from_city' => $own !== null,
        ];
    }

    /**
     * Where a driver stands against their city's limit.
     *
     * Cash in another currency counts at the administrators' rate. Cash in a
     * currency with no rate entered cannot be compared: it is listed in
     * `not_counted` and left out, rather than guessed.
     *
     * @param  array<string, int>  $held  currency => minor units, as DriverCash::heldBy gives it
     * @return array{level: string, currency: string, held_minor: int, limit_minor: ?int, warning_minor: ?int, over_by_minor: int, to_hand_in_minor: int, not_counted: list<array{currency: string, held_minor: int}>}
     */
    public function assess(?int $cityId, array $held): array
    {
        $limits = $this->forCity($cityId);
        $currency = $limits['currency'];
        $total = 0;
        $notCounted = [];

        foreach ($held as $heldCurrency => $minor) {
            $minor = (int) $minor;
            if ($minor <= 0) {
                continue;
            }

            if ($heldCurrency === $currency) {
                $total += $minor;

                continue;
            }

            $from = Currency::tryFrom((string) $heldCurrency);
            $to = Currency::tryFrom($currency);

            if ($from === null || $to === null || $this->rates->rateFor($from, $to) === null) {
                $notCounted[] = ['currency' => (string) $heldCurrency, 'held_minor' => $minor];

                continue;
            }

            $total += $this->rates->convert(Money::of($minor, $from), $to)->minor;
        }

        $limit = $limits['limit_minor'];
        $warning = $limits['warning_minor'];

        $level = match (true) {
            $limit === null => self::NONE,
            $total > $limit => self::OVER,
            $warning !== null && $total > $warning => self::WARNING,
            default => self::OK,
        };

        return [
            'level' => $level,
            'currency' => $currency,
            'held_minor' => $total,
            'limit_minor' => $limit,
            'warning_minor' => $warning,
            // How far over the limit, and what to hand in to be back under
            // the warning amount (where cash orders come again with room).
            'over_by_minor' => $limit === null ? 0 : max(0, $total - $limit),
            'to_hand_in_minor' => $warning === null ? 0 : ($level === self::OK ? 0 : max(0, $total - $warning)),
            'not_counted' => $notCounted,
        ];
    }

    private static function platformLimit(): ?int
    {
        $value = config('dispatch.cash_limit.limit_minor');

        return $value === null || (int) $value <= 0 ? null : (int) $value;
    }

    private static function platformWarning(): ?int
    {
        $value = config('dispatch.cash_limit.warning_minor');

        return $value === null || (int) $value <= 0 ? null : (int) $value;
    }
}
