<?php

declare(strict_types=1);

namespace App\Application\Promotions;

use App\Domain\Promotions\OfferKind;
use App\Domain\Promotions\OfferScope;
use App\Models\Offer;

/**
 * The words a customer sees for an offer, written by the system.
 *
 * Owners do not type the text customers read: it is built from the offer's
 * own settings, in the reader's language, so it can never say more than the
 * offer gives and needs no moderation. The owner's preview in the portal is
 * this same text.
 */
final class OfferText
{
    public static function money(int $minor, string $currency): string
    {
        return $currency === 'USD'
            ? '$'.number_format($minor / 100, 2, '.', ',')
            : number_format(intdiv($minor, 100), 0, ',', ' ').' FC';
    }

    /** "20% off the whole menu", "Buy 2, get 1 free on Pizzas", "Free delivery". */
    public static function headline(Offer $offer): string
    {
        $currency = (string) $offer->getAttribute('currency');
        $on = self::scopeText($offer);

        return match ($offer->getAttribute('kind')) {
            OfferKind::Percent => __(':percent% off :on', ['percent' => self::percent((int) $offer->getAttribute('percent_bps')), 'on' => $on]),
            OfferKind::Fixed => __(':amount off :on', ['amount' => self::money((int) $offer->getAttribute('amount_minor'), $currency), 'on' => $on]),
            OfferKind::FreeDelivery => __('Free delivery'),
            OfferKind::BuyXGetY => __('Buy :buy, get :get free on :on', [
                'buy' => (int) $offer->getAttribute('buy_quantity'),
                'get' => (int) $offer->getAttribute('get_quantity'),
                'on' => $on,
            ]),
            default => '',
        };
    }

    /**
     * The conditions, each as a short line: minimum order, cap, times, dates, limits.
     *
     * @return list<string>
     */
    public static function conditions(Offer $offer, string $timezone): array
    {
        $currency = (string) $offer->getAttribute('currency');
        $lines = [];

        $minimum = (int) $offer->getAttribute('min_subtotal_minor');
        if ($minimum > 0) {
            $lines[] = __('On orders of :amount or more', ['amount' => self::money($minimum, $currency)]);
        }

        $cap = $offer->getAttribute('max_discount_minor');
        if ($offer->getAttribute('kind') === OfferKind::Percent && $cap !== null) {
            $lines[] = __('Up to :amount off', ['amount' => self::money((int) $cap, $currency)]);
        }

        foreach ((array) ($offer->getAttribute('schedule') ?? []) as $slot) {
            $lines[] = __(':days, :from–:to', [
                'days' => self::days((array) ($slot['days'] ?? [])),
                'from' => (string) ($slot['from'] ?? ''),
                'to' => (string) ($slot['to'] ?? ''),
            ]);
        }

        $ends = $offer->getAttribute('ends_at');
        if ($ends !== null) {
            $lines[] = __('Until :date', ['date' => $ends->copy()->setTimezone($timezone)->format('d/m/Y H:i')]);
        }

        $perCustomer = $offer->getAttribute('max_uses_per_customer');
        if ($perCustomer !== null) {
            $lines[] = trans_choice('Once per customer|:count times per customer', (int) $perCustomer);
        }

        if ($offer->getAttribute('kind') === OfferKind::FreeDelivery) {
            $lines[] = __('Paid by the restaurant. A busy-time fee, if any, still applies.');
        }

        return $lines;
    }

    private static function scopeText(Offer $offer): string
    {
        return match ($offer->getAttribute('scope')) {
            OfferScope::Categories => trans_choice('one category|:count categories', count((array) $offer->getAttribute('target_ids'))),
            OfferScope::Items => trans_choice('one dish|:count dishes', count((array) $offer->getAttribute('target_ids'))),
            default => __('the whole menu'),
        };
    }

    private static function percent(int $bps): string
    {
        return $bps % 100 === 0 ? (string) intdiv($bps, 100) : rtrim(rtrim(number_format($bps / 100, 2, '.', ''), '0'), '.');
    }

    /** @param  array<int, mixed>  $days  ISO days, 1 = Monday */
    private static function days(array $days): string
    {
        $days = array_values(array_unique(array_map('intval', $days)));
        sort($days);

        if ($days === [1, 2, 3, 4, 5, 6, 7]) {
            return __('Every day');
        }
        if ($days === [1, 2, 3, 4, 5]) {
            return __('Monday to Friday');
        }
        if ($days === [6, 7]) {
            return __('Weekends');
        }

        $names = [1 => __('Mon'), 2 => __('Tue'), 3 => __('Wed'), 4 => __('Thu'), 5 => __('Fri'), 6 => __('Sat'), 7 => __('Sun')];

        return implode(', ', array_map(fn (int $d): string => $names[$d] ?? '', $days));
    }
}
