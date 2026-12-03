<?php

declare(strict_types=1);

namespace App\Domain\Menus;

/**
 * Dietary marks on a dish (audit G-125). Codes in the database, words on
 * screen (audit NF-063).
 */
enum DietaryMark: string
{
    case Vegetarian = 'vegetarian';
    case Vegan = 'vegan';
    case Halal = 'halal';
    case GlutenFree = 'gluten_free';
    case Spicy = 'spicy';
    case ContainsPork = 'contains_pork';
    case ContainsAlcohol = 'contains_alcohol';

    public function label(): string
    {
        return match ($this) {
            self::Vegetarian => __('Vegetarian'),
            self::Vegan => __('Vegan'),
            self::Halal => __('Halal'),
            self::GlutenFree => __('Gluten-free'),
            self::Spicy => __('Spicy'),
            self::ContainsPork => __('Contains pork'),
            self::ContainsAlcohol => __('Contains alcohol'),
        };
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $d): string => $d->value, self::cases());
    }

    /**
     * @param  array<int, mixed>|null  $codes
     * @return list<array{code: string, label: string}>
     */
    public static function describe(?array $codes): array
    {
        $out = [];
        foreach (self::cases() as $case) {
            if (in_array($case->value, $codes ?? [], true)) {
                $out[] = ['code' => $case->value, 'label' => $case->label()];
            }
        }

        return $out;
    }
}
