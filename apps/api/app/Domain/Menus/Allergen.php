<?php

declare(strict_types=1);

namespace App\Domain\Menus;

/**
 * The fourteen allergens food law asks a menu to declare (audit G-125).
 *
 * Stored on a dish as codes and put into words when shown, in the reader's
 * language (audit NF-063) - never as an English sentence in the database.
 */
enum Allergen: string
{
    case Gluten = 'gluten';
    case Crustaceans = 'crustaceans';
    case Eggs = 'eggs';
    case Fish = 'fish';
    case Peanuts = 'peanuts';
    case Soy = 'soy';
    case Milk = 'milk';
    case TreeNuts = 'tree_nuts';
    case Celery = 'celery';
    case Mustard = 'mustard';
    case Sesame = 'sesame';
    case Sulphites = 'sulphites';
    case Lupin = 'lupin';
    case Molluscs = 'molluscs';

    public function label(): string
    {
        return match ($this) {
            self::Gluten => __('Gluten'),
            self::Crustaceans => __('Crustaceans'),
            self::Eggs => __('Eggs'),
            self::Fish => __('Fish'),
            self::Peanuts => __('Peanuts'),
            self::Soy => __('Soy'),
            self::Milk => __('Milk'),
            self::TreeNuts => __('Tree nuts'),
            self::Celery => __('Celery'),
            self::Mustard => __('Mustard'),
            self::Sesame => __('Sesame'),
            self::Sulphites => __('Sulphites'),
            self::Lupin => __('Lupin'),
            self::Molluscs => __('Molluscs'),
        };
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $a): string => $a->value, self::cases());
    }

    /**
     * Codes as {code, label} pairs, in a stable order, ignoring anything
     * unknown (a code removed from the list later must not break a menu).
     *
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
