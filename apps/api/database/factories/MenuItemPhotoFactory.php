<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuItem;
use App\Models\MenuItemPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for MenuItemPhoto (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<MenuItemPhoto>
 */
class MenuItemPhotoFactory extends Factory
{
    protected $model = MenuItemPhoto::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'menu_item_id' => MenuItem::factory(),
            'path' => fake()->word(),
        ];
    }
}
