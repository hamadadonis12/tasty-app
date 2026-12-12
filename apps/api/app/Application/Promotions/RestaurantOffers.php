<?php

declare(strict_types=1);

namespace App\Application\Promotions;

use App\Application\Cities\CityDirectory;
use App\Application\Money\ExchangeRates;
use App\Domain\Promotions\RestaurantDiscountCode;
use App\Domain\Promotions\RestaurantDiscountCodes;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\Branch;
use Illuminate\Support\Carbon;

/**
 * The offers a restaurant row and a menu header show (HungerStation plan
 * F4): "20% off", with the conditions behind it.
 *
 * Built only from what exists. The rows of `promotions` are Explore
 * placements - where a restaurant appears - and carry no price, so they
 * make no label. What does take money off at one restaurant is a discount
 * code tied to it, asked from Growth through RestaurantDiscountCodes. Each
 * offer says the code to type at checkout and every limit the code has,
 * worded in the language of the request.
 *
 * Worked out on every request, never cached with the list or the menu: a
 * code switched off or used up must stop being offered at once.
 */
final class RestaurantOffers
{
    /** At most this many offers per restaurant: a row shows one. */
    private const LIMIT = 5;

    public function __construct(
        private readonly RestaurantDiscountCodes $codes,
        private readonly ExchangeRates $rates,
        private readonly CityDirectory $cities,
    ) {}

    /**
     * Each branch's offers, keyed by branch id; a branch with none has an
     * empty list. Amounts are in the branch's currency; a code whose
     * amounts cannot be converted (no exchange rate) is left out rather
     * than shown with a wrong figure.
     *
     * @param  iterable<Branch>  $branches
     * @return array<int, list<array{label: string, kind: string, conditions: list<string>}>>
     */
    public function forBranches(iterable $branches): array
    {
        $branches = collect($branches)->values();
        if ($branches->isEmpty()) {
            return [];
        }

        $codes = $this->codes->usableNow(
            $branches->map(fn (Branch $b): int => (int) $b->getAttribute('restaurant_id'))->unique()->values()->all(),
        );

        $offers = [];
        foreach ($branches as $branch) {
            $offers[(int) $branch->getKey()] = $this->forBranch($branch, $codes[(int) $branch->getAttribute('restaurant_id')] ?? []);
        }

        return $offers;
    }

    /**
     * @param  list<RestaurantDiscountCode>  $codes
     * @return list<array{label: string, kind: string, conditions: list<string>}>
     */
    private function forBranch(Branch $branch, array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $cityId = (int) $branch->getAttribute('city_id');
        $currency = Currency::tryFrom((string) $branch->getAttribute('currency')) ?? Currency::CDF;
        $timezone = (string) ($branch->getAttribute('timezone') ?: $this->cities->timezone($cityId));

        // Codes anyone may use before first-order ones; newest first within each.
        usort($codes, fn (RestaurantDiscountCode $a, RestaurantDiscountCode $b): int => $a->firstOrderOnly <=> $b->firstOrderOnly);

        $offers = [];
        foreach ($codes as $code) {
            if ($code->cityId !== null && $code->cityId !== $cityId) {
                continue;
            }

            $offer = $this->offer($code, $currency, $timezone);
            if ($offer !== null) {
                $offers[] = $offer;
            }

            if (count($offers) === self::LIMIT) {
                break;
            }
        }

        return $offers;
    }

    /**
     * @return array{label: string, kind: string, conditions: list<string>}|null
     */
    private function offer(RestaurantDiscountCode $code, Currency $currency, string $timezone): ?array
    {
        try {
            $amount = $code->amount === null ? null : $this->rates->convert($code->amount, $currency);
            $minimum = $code->minimumSubtotal === null ? null : $this->rates->convert($code->minimumSubtotal, $currency);
            $cap = $code->cap === null ? null : $this->rates->convert($code->cap, $currency);
        } catch (DomainException) {
            return null;
        }

        $percent = $code->kind === 'percent';
        if ($percent) {
            if ($code->percentBps <= 0) {
                return null;
            }
            $label = __(':percent% off', ['percent' => self::percent($code->percentBps)]);
        } else {
            if ($amount === null || $amount->minor <= 0) {
                return null;
            }
            $label = __(':amount off', ['amount' => self::money($amount)]);
        }

        $conditions = [__('Use the code :code at checkout.', ['code' => $code->code])];
        if ($minimum !== null && $minimum->minor > 0) {
            $conditions[] = __('On orders of :amount or more.', ['amount' => self::money($minimum)]);
        }
        if ($cap !== null) {
            $conditions[] = __('Up to :amount off.', ['amount' => self::money($cap)]);
        }
        // DiscountCodes::quote never takes more than the food.
        $conditions[] = __('On the food only: delivery is still charged.');
        if ($code->firstOrderOnly) {
            $conditions[] = __('For your first TastyLife order only.');
        }
        $conditions[] = $code->usesPerCustomer === 1
            ? __('Once per customer.')
            : __('Up to :count times per customer.', ['count' => $code->usesPerCustomer]);
        if ($code->limitedUses) {
            $conditions[] = __('While uses last.');
        }
        if ($code->endsAt !== null) {
            $conditions[] = __('Until :date.', ['date' => Carbon::instance($code->endsAt)->setTimezone($timezone)->format('d/m/Y H:i')]);
        }

        return [
            'label' => $label,
            'kind' => $percent ? 'percent_off' : 'amount_off',
            'conditions' => $conditions,
        ];
    }

    /** "20", or "12,5" (a dot in English). */
    private static function percent(int $bps): string
    {
        $text = rtrim(rtrim(number_format($bps / 100, 2, '.', ''), '0'), '.');

        return app()->getLocale() === 'en' ? $text : str_replace('.', ',', $text);
    }

    /** "20 000 FC", or "5 USD" / "5,50 USD", as the cart's messages write money. */
    private static function money(Money $money): string
    {
        $cents = $money->minor % 100 !== 0;
        $text = number_format($money->minor / 100, $cents ? 2 : 0, ',', ' ');

        return $text.' '.($money->currency === Currency::CDF ? 'FC' : $money->currency->value);
    }
}
