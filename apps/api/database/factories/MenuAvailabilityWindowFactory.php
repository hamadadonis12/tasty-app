<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuAvailabilityWindow;
use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for MenuAvailabilityWindow (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<MenuAvailabilityWindow>
 */
class MenuAvailabilityWindowFactory extends Factory
{
    protected $model = MenuAvailabilityWindow::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            // Belongs to an item (or, instead, a category: exactly one).
            'menu_item_id' => MenuItem::factory(),
            'weekday' => 1,
            'starts_at' => '08:00:00',
            'ends_at' => '11:00:00',
        ];
    }
}
