<?php

declare(strict_types=1);

namespace App\Application\Pricing;

use App\Application\Money\ExchangeRates;
use App\Application\Restaurants\StorefrontOffers;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Money;
use App\Models\Branch;
use App\Models\DiscountCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Answers the Catalogue's StorefrontOffers port (customer app "Deals") from
 * the discount codes checkout already accepts (audit G-127).
 *
 * Only advertised codes, and only those that would be accepted right now
 * for an order from the branch: active, started, not ended, not used up,
 * and either for any restaurant or for this one, in any city or in the
 * branch's. Per-customer limits (one use each, first order only) cannot be
 * checked for a list everybody sees; they are sent as conditions and
 * checkout still applies them.
 */
final class StorefrontOfferList implements StorefrontOffers
{
    public function __construct(private readonly ExchangeRates $rates) {}

    public function forBranches(iterable $branches): array
    {
        $list = [];
        foreach ($branches as $branch) {
            $list[(int) $branch->getKey()] = $branch;
        }

        if ($list === []) {
            return [];
        }

        $now = Carbon::now();
        $restaurantIds = array_values(array_unique(array_map(fn (Branch $b): int => (int) $b->restaurant_id, $list)));
        $cityIds = array_values(array_unique(array_map(fn (Branch $b): int => (int) $b->getAttribute('city_id'), $list)));

        $codes = DiscountCode::query()
            ->where('advertised', true)
            ->where('active', true)
            ->where('starts_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(fn (Builder $q) => $q->whereNull('max_uses_total')->orWhereColumn('uses_count', '<', 'max_uses_total'))
            ->where(fn (Builder $q) => $q->whereNull('restaurant_id')->orWhereIn('restaurant_id', $restaurantIds))
            ->where(fn (Builder $q) => $q->whereNull('city_id')->orWhereIn('city_id', $cityIds))
            ->orderBy('id')
            ->limit(200)
            ->get();

        $offers = [];
        foreach ($list as $branchId => $branch) {
            $currency = (string) ($branch->getAttribute('currency') ?? 'CDF');
            $rows = [];
            foreach ($codes as $code) {
                $restaurantId = $code->getAttribute('restaurant_id');
                $cityId = $code->getAttribute('city_id');
                if ($restaurantId !== null && (int) $restaurantId !== (int) $branch->restaurant_id) {
                    continue;
                }
                if ($cityId !== null && (int) $cityId !== (int) $branch->getAttribute('city_id')) {
                    continue;
                }
                $rows[] = $this->present($code, $currency);
            }

            // Best first: the biggest saving on a typical bag, then the one
            // ending soonest, then the oldest code.
            usort($rows, fn (array $a, array $b): int => [$b['saving_bps'], $a['ends_at'] ?? '9999'] <=> [$a['saving_bps'], $b['ends_at'] ?? '9999']);
            $offers[$branchId] = array_slice($rows, 0, 3);
        }

        return $offers;
    }

    /**
     * @return array{id: string, code: string, kind: string, percent_bps: int, amount_minor: int, currency: string, min_subtotal_minor: int, max_discount_minor: ?int, first_order_only: bool, ends_at: ?string, saving_bps: int}
     */
    private function present(DiscountCode $code, string $branchCurrency): array
    {
        $max = $code->getAttribute('max_discount_minor');

        return [
            'id' => (string) $code->getAttribute('public_id'),
            'code' => (string) $code->getAttribute('code'),
            'kind' => (string) $code->getAttribute('kind'),
            'percent_bps' => (int) $code->getAttribute('percent_bps'),
            'amount_minor' => (int) $code->getAttribute('amount_minor'),
            'currency' => (string) $code->getAttribute('currency'),
            'min_subtotal_minor' => (int) $code->getAttribute('min_subtotal_minor'),
            'max_discount_minor' => $max === null ? null : (int) $max,
            'first_order_only' => (bool) $code->getAttribute('first_order_only'),
            'ends_at' => $code->getAttribute('ends_at')?->toIso8601String(),
            'saving_bps' => $this->savingBps($code, $branchCurrency),
        ];
    }

    /**
     * The code's saving on a typical bag, in hundredths of a percent, so a
     * percentage and a fixed amount can be ranked together. 0 when a fixed
     * amount cannot be converted to the branch's money.
     */
    private function savingBps(DiscountCode $code, string $branchCurrency): int
    {
        try {
            $reference = $this->in((int) config('orders.offers_reference_basket_centimes', 2_000_000), 'CDF', $branchCurrency);
            if ($reference <= 0) {
                return 0;
            }

            $codeCurrency = (string) $code->getAttribute('currency');
            $max = $code->getAttribute('max_discount_minor');

            $saving = $code->getAttribute('kind') === 'percent'
                ? intdiv($reference * (int) $code->getAttribute('percent_bps'), 10000)
                : $this->in((int) $code->getAttribute('amount_minor'), $codeCurrency, $branchCurrency);

            if ($max !== null) {
                $saving = min($saving, $this->in((int) $max, $codeCurrency, $branchCurrency));
            }

            return (int) min(10000, intdiv(max(0, $saving) * 10000, $reference));
        } catch (Throwable) {
            return 0;
        }
    }

    private function in(int $minor, string $from, string $to): int
    {
        if ($minor === 0 || $from === $to) {
            return $minor;
        }

        return $this->rates->convert(Money::of($minor, $from), Currency::from($to))->minor;
    }
}
