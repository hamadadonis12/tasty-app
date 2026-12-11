<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Menus\MenuImages;
use App\Application\Menus\MenuSchedule;
use App\Application\Ratings\OrderRatings;
use App\Domain\Menus\Allergen;
use App\Domain\Menus\DietaryMark;
use App\Models\Branch;
use App\Models\City;
use App\Models\Cuisine;
use App\Models\District;
use App\Models\MenuCombo;
use App\Models\MenuComboItem;
use App\Models\MenuItem;
use App\Models\MenuItemPhoto;
use App\Models\Restaurant;
use App\Models\Tag;
use App\Support\Localized;

/**
 * The catalogue fields the apps show, in one place (audit G-111, G-125).
 *
 * Codes travel with their words: an app can match on `code` and show
 * `name`/`label`, which is already in the reader's language.
 */
final class CataloguePresenter
{
    /** @return array{code: string, name: string} */
    public static function listEntry(Cuisine|Tag $entry): array
    {
        return ['code' => (string) $entry->getAttribute('code'), 'name' => Localized::pick($entry, 'name')];
    }

    /**
     * Cuisines, tags, district and rating for a storefront.
     *
     * @return array<string, mixed>
     */
    public static function storefront(Restaurant $restaurant, Branch $branch): array
    {
        $district = $branch->getRelationValue('district');

        return [
            'cuisines' => $restaurant->getRelationValue('cuisines')?->where('active', true)->map(fn (Cuisine $c): array => self::listEntry($c))->values()->all() ?? [],
            'tags' => $restaurant->getRelationValue('tags')?->where('active', true)->map(fn (Tag $t): array => self::listEntry($t))->values()->all() ?? [],
            'district' => $district instanceof District ? ['id' => $district->getAttribute('public_id'), 'name' => $district->getAttribute('name')] : null,
            'rating' => OrderRatings::summary((int) $restaurant->getAttribute('rating_count'), (int) $restaurant->getAttribute('rating_total')),
            'currency' => (string) ($branch->getAttribute('currency') ?? 'CDF'),
        ];
    }

    /**
     * A restaurant's logo or cover picture as a link the apps may load
     * (plan §6): only over https, null otherwise.
     *
     * The column holds either a full link or a path on the picture disk
     * the dish photos use. A plain-http link is never sent: the apps would
     * refuse it, or load it in the clear.
     */
    public static function pictureUrl(mixed $path): ?string
    {
        $path = trim((string) $path);

        if ($path === '') {
            return null;
        }

        $url = preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1 ? $path : MenuImages::url($path);

        return $url !== null && str_starts_with(strtolower($url), 'https://') ? $url : null;
    }

    /**
     * Allergens, dietary marks, gallery and serving times for a dish.
     *
     * @return array<string, mixed>
     */
    public static function itemDetails(MenuItem $item, ?Branch $branch = null): array
    {
        $schedule = app(MenuSchedule::class);
        $windows = $schedule->windowsFor($item);

        return [
            'allergens' => Allergen::describe($item->getAttribute('allergens')),
            'dietary' => DietaryMark::describe($item->getAttribute('dietary')),
            'photos' => $item->getRelationValue('photos')?->map(fn (MenuItemPhoto $p): array => [
                'id' => $p->getAttribute('public_id'),
                'url' => MenuImages::url((string) $p->getAttribute('path')),
            ])->values()->all() ?? [],
            'serving_times' => MenuSchedule::present($windows),
            'served_now' => $branch === null ? true : $schedule->isServedNow($item, $branch),
        ];
    }

    /** @return array<string, mixed> */
    public static function combo(MenuCombo $combo): array
    {
        return [
            'id' => $combo->getAttribute('public_id'),
            'name' => $combo->getAttribute('name'),
            'description' => $combo->getAttribute('description'),
            'price_centimes' => (int) $combo->getAttribute('price_centimes'),
            'active' => (bool) $combo->getAttribute('active'),
            'position' => (int) $combo->getAttribute('position'),
            'items' => $combo->getRelationValue('components')?->map(fn (MenuComboItem $c): array => [
                'item_id' => $c->getRelationValue('item')?->getAttribute('public_id'),
                'name' => $c->getRelationValue('item')?->getAttribute('name'),
                'quantity' => (int) $c->getAttribute('quantity'),
            ])->values()->all() ?? [],
        ];
    }

    /** @return array<string, mixed> */
    public static function city(City $city): array
    {
        return [
            'id' => $city->getAttribute('public_id'),
            'code' => $city->getAttribute('code'),
            'name' => $city->getAttribute('name'),
            'country_code' => $city->getAttribute('country_code'),
            'timezone' => $city->getAttribute('timezone'),
            'currency' => $city->getAttribute('currency'),
            'support' => [
                'phone' => $city->getAttribute('support_phone'),
                'email' => $city->getAttribute('support_email'),
                'whatsapp' => $city->getAttribute('support_whatsapp'),
            ],
            'active' => (bool) $city->getAttribute('active'),
            'is_default' => (bool) $city->getAttribute('is_default'),
        ];
    }
}
