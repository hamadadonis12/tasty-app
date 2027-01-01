<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Menus\ComboSaving;
use App\Application\Menus\MenuImages;
use App\Application\Menus\MenuSchedule;
use App\Application\Ratings\OrderRatings;
use App\Application\Restaurants\RestaurantImages;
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
     * Cuisines, tags, district, rating and pictures for a storefront. The
     * cover is the branch's own when it has one, the restaurant's otherwise;
     * null for none (the app then shows a food photo for the cuisine).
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
            // How to show the restaurant while closed or busy, as it chose (owner request).
            'status_look' => $restaurant->statusLook(),
        ] + RestaurantImages::present($restaurant, $branch);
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
    public static function combo(MenuCombo $combo, ?Branch $branch = null): array
    {
        $saving = ComboSaving::of($combo, $branch);

        return [
            'id' => $combo->getAttribute('public_id'),
            'name' => $combo->getAttribute('name'),
            'description' => $combo->getAttribute('description'),
            'price_centimes' => (int) $combo->getAttribute('price_centimes'),
            // The dishes bought one by one, and what the combo saves (S4):
            // at the branch's own prices on a customer menu, else at the menu
            // price. The saving is never below zero.
            'separate_price_centimes' => $saving['separate_price_centimes'],
            'saving_centimes' => $saving['saving_centimes'],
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
