<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuCombo;
use App\Models\MenuComboItem;
use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for MenuComboItem (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<MenuComboItem>
 */
class MenuComboItemFactory extends Factory
{
    protected $model = MenuComboItem::class;

    public function definition(): array
    {
        return [
            'menu_combo_id' => MenuCombo::factory(),
            'menu_item_id' => MenuItem::factory(),
        ];
    }
}
