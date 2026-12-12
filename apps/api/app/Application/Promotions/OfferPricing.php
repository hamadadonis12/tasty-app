<?php

declare(strict_types=1);

namespace App\Application\Promotions;

use App\Domain\Promotions\OfferKind;
use App\Domain\Promotions\OfferReview;
use App\Domain\Promotions\OfferScope;
use App\Domain\Promotions\PromotionState;
use App\Models\Branch;
use App\Models\MenuItem;
use App\Models\Offer;
use App\Models\OfferRedemption;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Restaurant offers at checkout (restaurant portal, "Offers").
 *
 * One offer per order: the one worth most to the customer, worked out on the
 * server from the basket as priced by the cart check. An offer applies only
 * while it is active, approved, inside its dates and, when it has happy-hour
 * times, inside one of them on the branch's own clock. Its limits (total
 * uses, uses per customer) are checked when the cart is priced and again when
 * the order is placed, under a lock on the offer, so two phones racing for the
 * last use get one success. A use on an order that is then cancelled is given
 * back.
 *
 * The restaurant pays for it: the amount comes off its statement.
 *
 * Applied before a discount code and points: those then count from what is
 * left of the food. An offer never takes off more than the food (or, for
 * free delivery, the delivery fee).
 */
final class OfferPricing
{
    /**
     * The offers customers can use at this branch right now.
     *
     * @return Collection<int, Offer>
     */
    public function visibleAt(Branch $branch, ?CarbonImmutable $now = null, bool $lock = false): Collection
    {
        $now ??= CarbonImmutable::now();

        $query = Offer::query()
            ->where('restaurant_id', $branch->getAttribute('restaurant_id'))
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->getKey()))
            ->where('state', PromotionState::Active->value)
            ->where('review_status', OfferReview::Approved->value)
            ->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(fn ($q) => $q->whereNull('max_uses_total')->orWhereColumn('uses_count', '<', 'max_uses_total'))
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $timezone = (string) ($branch->getAttribute('timezone') ?: 'Africa/Kinshasa');

        return $query->get()->filter(fn (Offer $o): bool => self::inSchedule($o, $now->setTimezone($timezone)))->values();
    }

    /**
     * Whether the moment falls in one of the offer's happy-hour times (always,
     * when it has none). Times are on the branch's clock; "to" is not included.
     */
    public static function inSchedule(Offer $offer, CarbonImmutable $local): bool
    {
        $schedule = (array) ($offer->getAttribute('schedule') ?? []);
        if ($schedule === []) {
            return true;
        }

        $day = (int) $local->isoWeekday();
        $time = $local->format('H:i');

        foreach ($schedule as $slot) {
            $days = array_map('intval', (array) ($slot['days'] ?? []));
            if (in_array($day, $days, true) && $time >= (string) ($slot['from'] ?? '') && $time < (string) ($slot['to'] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The best offer for this basket, or null.
     *
     * @param  array<int, array<string, mixed>>  $lines  the cart check's priced lines
     * @return array{offer_id: int, id: string, label: string, terms: array<string, mixed>, food_minor: int, delivery_minor: int, amount_minor: int}|null
     */
    public function best(
        Branch $branch,
        array $lines,
        int $subtotal,
        int $deliveryFee,
        bool $pickup,
        string $currency,
        ?int $customerId,
        bool $lock = false,
        ?CarbonImmutable $now = null,
    ): ?array {
        $offers = $this->visibleAt($branch, $now, $lock)
            ->filter(fn (Offer $o): bool => (string) $o->getAttribute('currency') === $currency);

        if ($offers->isEmpty() || $subtotal <= 0) {
            return null;
        }

        $categories = $this->categoriesOf($lines);
        $best = null;

        foreach ($offers as $offer) {
            if ($subtotal < (int) $offer->getAttribute('min_subtotal_minor')) {
                continue;
            }

            if ($customerId !== null && ! $this->customerMayUse($offer, $customerId)) {
                continue;
            }

            [$food, $delivery] = $this->value($offer, $lines, $categories, $subtotal, $deliveryFee, $pickup);
            $amount = $food + $delivery;

            if ($amount > 0 && ($best === null || $amount > $best['amount_minor'])) {
                $best = [
                    'offer_id' => (int) $offer->getKey(),
                    'id' => (string) $offer->getAttribute('public_id'),
                    'label' => OfferText::headline($offer),
                    'terms' => self::terms($offer),
                    'food_minor' => $food,
                    'delivery_minor' => $delivery,
                    'amount_minor' => $amount,
                ];
            }
        }

        return $best;
    }

    /**
     * What an offer takes off: [food, delivery].
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, int>  $categories  menu item id => category id
     * @return array{0: int, 1: int}
     */
    public function value(Offer $offer, array $lines, array $categories, int $subtotal, int $deliveryFee, bool $pickup): array
    {
        $kind = $offer->getAttribute('kind');

        if ($kind === OfferKind::FreeDelivery) {
            return [0, $pickup ? 0 : max(0, $deliveryFee)];
        }

        $eligible = array_values(array_filter($lines, fn (array $line): bool => $this->applies($offer, $line, $categories)));
        $base = array_sum(array_map(fn (array $l): int => (int) $l['line_total_centimes'], $eligible));

        $food = match ($kind) {
            OfferKind::Percent => min(
                intdiv($base * (int) $offer->getAttribute('percent_bps'), 10000),
                $offer->getAttribute('max_discount_minor') === null ? PHP_INT_MAX : (int) $offer->getAttribute('max_discount_minor'),
            ),
            OfferKind::Fixed => min((int) $offer->getAttribute('amount_minor'), $base),
            OfferKind::BuyXGetY => self::freeUnits($eligible, (int) $offer->getAttribute('buy_quantity'), (int) $offer->getAttribute('get_quantity')),
            default => 0,
        };

        return [max(0, min($food, $subtotal)), 0];
    }

    /**
     * Buy X, get Y free: every X + Y dishes, the Y cheapest are free. Dishes
     * are taken most expensive first, so the customer always pays for the
     * dearer ones and the restaurant knows exactly what it gives.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public static function freeUnits(array $lines, int $buy, int $get): int
    {
        if ($buy < 1 || $get < 1) {
            return 0;
        }

        $units = [];
        foreach ($lines as $line) {
            $quantity = max(0, (int) $line['quantity']);
            $unit = $quantity > 0 ? intdiv((int) $line['line_total_centimes'], $quantity) : 0;
            for ($i = 0; $i < $quantity; $i++) {
                $units[] = $unit;
            }
        }

        rsort($units);
        $group = $buy + $get;
        $free = 0;

        foreach (array_chunk($units, $group) as $chunk) {
            if (count($chunk) < $group) {
                break;
            }
            $free += array_sum(array_slice($chunk, $buy));
        }

        return $free;
    }

    /**
     * What an offer gives, as data, kept with the order (orders.offer_terms)
     * so its words can be written later in the reader's language.
     *
     * @return array<string, mixed>
     */
    public static function terms(Offer $offer): array
    {
        return [
            'kind' => $offer->getAttribute('kind')?->value,
            'percent_bps' => (int) $offer->getAttribute('percent_bps'),
            'amount_minor' => (int) $offer->getAttribute('amount_minor'),
            'buy_quantity' => (int) $offer->getAttribute('buy_quantity'),
            'get_quantity' => (int) $offer->getAttribute('get_quantity'),
            'currency' => (string) $offer->getAttribute('currency'),
            'scope' => $offer->getAttribute('scope')?->value,
            'target_ids' => array_values((array) ($offer->getAttribute('target_ids') ?? [])),
        ];
    }

    /**
     * The headline for terms kept with an order, in the reader's language.
     *
     * @param  array<string, mixed>|null  $terms
     */
    public static function headlineFor(?array $terms): ?string
    {
        if ($terms === null || ! isset($terms['kind'])) {
            return null;
        }

        return OfferText::headline(new Offer($terms));
    }

    /**
     * Record the use with the order. Runs inside the order's transaction,
     * after best() was called with $lock = true.
     */
    public function redeem(int $offerId, int $orderId, int $customerId, int $amount, string $currency): void
    {
        Offer::whereKey($offerId)->increment('uses_count');

        OfferRedemption::create([
            'offer_id' => $offerId,
            'order_id' => $orderId,
            'customer_id' => $customerId,
            'amount_minor' => $amount,
            'currency' => $currency,
            'status' => 'applied',
        ]);
    }

    /** Give the use back when the order is cancelled. */
    public function release(int $orderId): void
    {
        DB::transaction(function () use ($orderId): void {
            $redemption = OfferRedemption::where('order_id', $orderId)->where('status', 'applied')->lockForUpdate()->first();

            if ($redemption === null) {
                return;
            }

            $redemption->forceFill(['status' => 'released'])->save();
            Offer::whereKey($redemption->getAttribute('offer_id'))->where('uses_count', '>', 0)->decrement('uses_count');
        });
    }

    private function customerMayUse(Offer $offer, int $customerId): bool
    {
        $limit = $offer->getAttribute('max_uses_per_customer');
        if ($limit === null) {
            return true;
        }

        $used = OfferRedemption::where('offer_id', $offer->getKey())
            ->where('customer_id', $customerId)
            ->where('status', 'applied')
            ->count();

        return $used < (int) $limit;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<int, int>  $categories
     */
    private function applies(Offer $offer, array $line, array $categories): bool
    {
        $targets = array_map('intval', (array) ($offer->getAttribute('target_ids') ?? []));
        $item = isset($line['_model_id']) ? (int) $line['_model_id'] : null;

        return match ($offer->getAttribute('scope')) {
            OfferScope::Items => $item !== null && in_array($item, $targets, true),
            OfferScope::Categories => $item !== null && in_array($categories[$item] ?? 0, $targets, true),
            // The whole menu, meal deals included.
            default => true,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, int>
     */
    private function categoriesOf(array $lines): array
    {
        $ids = array_values(array_filter(array_map(fn (array $l): ?int => isset($l['_model_id']) ? (int) $l['_model_id'] : null, $lines)));

        return $ids === [] ? [] : MenuItem::withTrashed()->whereIn('id', $ids)->pluck('menu_category_id', 'id')
            ->map(fn ($id): int => (int) $id)->all();
    }
}
