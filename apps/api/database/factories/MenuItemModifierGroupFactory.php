<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuItem;
use App\Models\MenuItemModifierGroup;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for MenuItemModifierGroup (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<MenuItemModifierGroup>
 */
class MenuItemModifierGroupFactory extends Factory
{
    protected $model = MenuItemModifierGroup::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'menu_item_id' => MenuItem::factory(),
            'name' => fake()->words(2, true),
        ];
    }
}
