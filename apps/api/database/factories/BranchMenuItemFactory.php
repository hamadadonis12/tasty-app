<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for BranchMenuItem (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<BranchMenuItem>
 */
class BranchMenuItemFactory extends Factory
{
    protected $model = BranchMenuItem::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'menu_item_id' => MenuItem::factory(),
        ];
    }
}
