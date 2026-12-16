<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Models\MenuCombo;
use App\Models\MenuComboItem;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Meal deals near the customer for the Offer zone (TastyLife Plus
 * package): combos that save something, biggest saving first, each naming
 * the branch to open.
 */
final class MealDealsTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function combo(string $name, int $price, int $active = 1): MenuCombo
    {
        $combo = MenuCombo::factory()->create(['restaurant_id' => $this->restaurant->id, 'name' => $name, 'price_centimes' => $price, 'active' => (bool) $active]);
        $fries = MenuItem::factory()->create(['menu_category_id' => $this->category->id, 'name' => 'Fries '.$name, 'price_centimes' => 300000]);
        MenuComboItem::factory()->create(['menu_combo_id' => $combo->id, 'menu_item_id' => $this->dish->id, 'quantity' => 1]);
        MenuComboItem::factory()->create(['menu_combo_id' => $combo->id, 'menu_item_id' => $fries->id, 'quantity' => 1]);

        return $combo;
    }

    #[Test]
    public function combos_that_save_are_listed_biggest_saving_first_with_their_branch(): void
    {
        // Burger 8 500 + fries 3 000 = 11 500 FC apart.
        $this->combo('Small saving', 1100000);
        $big = $this->combo('Big saving', 900000);
        $this->combo('No saving', 1150000);
        $this->combo('Switched off', 500000, 0);

        $this->getJson('/api/v1/customer/meal-deals?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $big->public_id)
            ->assertJsonPath('data.0.saving_centimes', 250000)
            ->assertJsonPath('data.0.separate_price_centimes', 1150000)
            ->assertJsonPath('data.0.branch.id', $this->branch->public_id)
            ->assertJsonPath('data.0.restaurant.name', 'Burger Lab')
            ->assertJsonPath('data.1.saving_centimes', 50000);
    }

    #[Test]
    public function a_point_is_required(): void
    {
        $this->getJson('/api/v1/customer/meal-deals')->assertUnprocessable();
    }
}
