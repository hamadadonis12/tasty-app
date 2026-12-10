<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for MenuItemModifier (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<MenuItemModifier>
 */
class MenuItemModifierFactory extends Factory
{
    protected $model = MenuItemModifier::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'menu_item_modifier_group_id' => MenuItemModifierGroup::factory(),
            'name' => fake()->words(2, true),
        ];
    }
}
