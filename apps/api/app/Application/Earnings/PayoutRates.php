<?php

declare(strict_types=1);

namespace App\Application\Earnings;

use App\Application\Money\ExchangeRates;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Money;
use Carbon\CarbonInterface;

/**
 * What a driver is paid for carrying an order (audit G-175, NF-050).
 *
 * The rates are set once, in francs (config/dispatch.php, `payout`). A
 * delivery is paid in its order's currency: a dollar order pays the franc
 * rate converted at the exchange rate in force when the delivery opened, so
 * a driver's dollar earnings are dollars and never a franc amount labelled
 * as dollars. With no rate entered for the pair the payout stays in francs,
 * labelled as francs, rather than holding up dispatch for a missing rate.
 */
final class PayoutRates
{
    public function __construct(private readonly ExchangeRates $rates) {}

    /** The payout for a dropoff leg of this many H3 rings, in $currency when a rate allows. */
    public function forDistance(int $gridDistance, Currency $currency, ?CarbonInterface $at = null): Money
    {
        $francs = (int) config('dispatch.payout.base_centimes')
            + ($gridDistance * (int) config('dispatch.payout.per_ring_centimes'));

        return $this->inCurrency($francs, $currency, $at);
    }

    /**
     * The flat base of a payout in $currency, for the earnings breakdown.
     * Converted at the same moment as the payout it explains.
     */
    public function base(Currency $currency, ?CarbonInterface $at = null): int
    {
        return $this->inCurrency((int) config('dispatch.payout.base_centimes'), $currency, $at)->minor;
    }

    private function inCurrency(int $francs, Currency $currency, ?CarbonInterface $at): Money
    {
        $money = Money::of($francs, Currency::CDF);

        if ($currency === Currency::CDF || $this->rates->rateFor(Currency::CDF, $currency, $at) === null) {
            return $money;
        }

        return $this->rates->convert($money, $currency, $at);
    }
}
