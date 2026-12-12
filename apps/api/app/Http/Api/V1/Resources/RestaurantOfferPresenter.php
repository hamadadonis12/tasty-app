<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Promotions\OfferPricing;
use App\Application\Promotions\OfferText;
use App\Domain\Promotions\OfferReview;
use App\Domain\Promotions\OfferScope;
use App\Domain\Promotions\PromotionState;
use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Offer;
use Carbon\CarbonImmutable;

/**
 * A restaurant offer as the portals and the customer app see it.
 *
 * `customer_text` is exactly what customers read (OfferText), so the
 * owner's preview and the app never disagree.
 */
final class RestaurantOfferPresenter
{
    /** @return array<string, mixed> */
    public static function forOwner(Offer $offer, string $timezone): array
    {
        $state = $offer->getAttribute('state');
        $review = $offer->getAttribute('review_status');
        $scope = $offer->getAttribute('scope');
        $targets = (array) ($offer->getAttribute('target_ids') ?? []);
        $branch = $offer->getRelationValue('branch');

        return [
            'id' => $offer->getAttribute('public_id'),
            'name' => $offer->getAttribute('name'),
            'kind' => $offer->getAttribute('kind')?->value,
            'percent_bps' => (int) $offer->getAttribute('percent_bps'),
            'amount_minor' => (int) $offer->getAttribute('amount_minor'),
            'max_discount_minor' => $offer->getAttribute('max_discount_minor'),
            'buy_quantity' => (int) $offer->getAttribute('buy_quantity'),
            'get_quantity' => (int) $offer->getAttribute('get_quantity'),
            'currency' => $offer->getAttribute('currency'),
            'scope' => $scope?->value,
            'targets' => match ($scope) {
                OfferScope::Items => MenuItem::withTrashed()->whereIn('id', $targets)->orderBy('name')->get(['public_id', 'name'])
                    ->map(fn (MenuItem $i): array => ['id' => $i->public_id, 'name' => $i->name])->all(),
                OfferScope::Categories => MenuCategory::withTrashed()->whereIn('id', $targets)->orderBy('name')->get(['public_id', 'name'])
                    ->map(fn (MenuCategory $c): array => ['id' => $c->getAttribute('public_id'), 'name' => $c->getAttribute('name')])->all(),
                default => [],
            },
            'branch' => $branch instanceof Branch ? ['id' => $branch->public_id, 'name' => $branch->name] : null,
            'min_subtotal_minor' => (int) $offer->getAttribute('min_subtotal_minor'),
            'schedule' => $offer->getAttribute('schedule') ?? [],
            // On the branch's clock (with its offset), as the portal's form types them.
            'starts_at' => $offer->getAttribute('starts_at')?->copy()->setTimezone($timezone)->toIso8601String(),
            'ends_at' => $offer->getAttribute('ends_at')?->copy()->setTimezone($timezone)->toIso8601String(),
            'max_uses_total' => $offer->getAttribute('max_uses_total'),
            'max_uses_per_customer' => $offer->getAttribute('max_uses_per_customer'),
            'uses_count' => (int) $offer->getAttribute('uses_count'),
            'state' => $state instanceof PromotionState ? $state->value : null,
            'state_label' => $state instanceof PromotionState ? $state->label() : null,
            'review_status' => $review instanceof OfferReview ? $review->value : null,
            'review_note' => $offer->getAttribute('review_note'),
            // Whether a customer ordering now would get it (dates, times, limits).
            'live_now' => self::liveNow($offer, $timezone),
            'customer_text' => self::customerText($offer, $timezone),
            'created_at' => $offer->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /** @return array{headline: string, conditions: list<string>} */
    public static function customerText(Offer $offer, string $timezone): array
    {
        return ['headline' => OfferText::headline($offer), 'conditions' => OfferText::conditions($offer, $timezone)];
    }

    public static function liveNow(Offer $offer, string $timezone): bool
    {
        $now = CarbonImmutable::now();
        $total = $offer->getAttribute('max_uses_total');

        return $offer->getAttribute('state') === PromotionState::Active
            && $offer->getAttribute('review_status') === OfferReview::Approved
            && $offer->getAttribute('starts_at')->lte($now)
            && ($offer->getAttribute('ends_at') === null || $offer->getAttribute('ends_at')->gt($now))
            && ($total === null || (int) $offer->getAttribute('uses_count') < (int) $total)
            && OfferPricing::inSchedule($offer, $now->setTimezone($timezone));
    }
}
