<?php

declare(strict_types=1);

namespace App\Domain\Customers;

/**
 * What a customer has said they eat, or do not (TL-005). Codes in the
 * database, words on screen. Allergies use the menu's own allergen codes
 * (App\Domain\Menus\Allergen), so a dish can be checked against them.
 */
enum DietaryPreference: string
{
    case Vegetarian = 'vegetarian';
    case Vegan = 'vegan';
    case Halal = 'halal';
    case GlutenFree = 'gluten_free';
    case NoPork = 'no_pork';
    case NoAlcohol = 'no_alcohol';
    case NotSpicy = 'not_spicy';

    public function label(): string
    {
        return match ($this) {
            self::Vegetarian => __('Vegetarian'),
            self::Vegan => __('Vegan'),
            self::Halal => __('Halal'),
            self::GlutenFree => __('Gluten-free'),
            self::NoPork => __('No pork'),
            self::NoAlcohol => __('No alcohol'),
            self::NotSpicy => __('Not spicy'),
        };
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $d): string => $d->value, self::cases());
    }
}
