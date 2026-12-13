<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Domain\Providers\H3Index;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging QA Q1 (food safety): allergens and dietary marks saved in the
 * restaurant portal never reached a customer who found a dish by search, so
 * a Milk allergy with "Fits my diet" on still listed Cheese Burger.
 */
final class DishMarksInSearchTest extends TestCase
{
    use RefreshDatabase;

    private const GOMBE = [-4.3167, 15.3000];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'UTC'));

        $h3 = app(H3Index::class);
        $zone = DeliveryZone::create(['name' => 'Gombe', 'active' => true]);
        foreach ($h3->gridDisk($h3->latLngToCell(self::GOMBE[0], self::GOMBE[1], (int) config('dispatch.h3.resolution')), 3) as $cell) {
            DeliveryZoneCell::create(['delivery_zone_id' => $zone->id, 'h3_cell' => $cell]);
        }

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $branch = Branch::factory()->create([
            'restaurant_id' => $restaurant->id,
            'delivery_zone_id' => $zone->id,
            'lat' => self::GOMBE[0],
            'lng' => self::GOMBE[1],
            'timezone' => 'Africa/Kinshasa',
        ]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '23:00:00')->create(['branch_id' => $branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Burgers']);
        MenuItem::factory()->create([
            'menu_category_id' => $category->id,
            'name' => 'Cheese Burger',
            'description' => '',
            'allergens' => ['gluten', 'milk'],
            'dietary' => ['halal'],
        ]);
        MenuItem::factory()->create([
            'menu_category_id' => $category->id,
            'name' => 'Plain Burger',
            'description' => '',
            'allergens' => ['gluten'],
            'dietary' => [],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return list<array<string, mixed>>
     */
    private function dishes(array $extra = [], array $headers = []): array
    {
        return $this->getJson('/api/v1/customer/search?'.http_build_query(['q' => 'burger', 'lat' => self::GOMBE[0], 'lng' => self::GOMBE[1]] + $extra), $headers)
            ->assertOk()->json('data.dishes');
    }

    #[Test]
    public function a_dish_found_by_search_carries_its_allergens_and_marks_in_the_readers_language(): void
    {
        $cheese = collect($this->dishes(headers: ['Accept-Language' => 'fr']))->firstWhere('name', 'Cheese Burger');

        $this->assertNotNull($cheese);
        $this->assertSame(['gluten', 'milk'], array_column($cheese['allergens'], 'code'));
        $this->assertSame('Lait', $cheese['allergens'][1]['label']);
        $this->assertSame(['halal'], array_column($cheese['dietary'], 'code'));
    }

    #[Test]
    public function a_dish_with_an_allergen_the_customer_avoids_is_left_out(): void
    {
        $this->assertSame(['Cheese Burger', 'Plain Burger'], array_column($this->dishes(), 'name'));
        $this->assertSame(['Plain Burger'], array_column($this->dishes(['avoid' => ['milk']]), 'name'));
        $this->assertSame([], array_column($this->dishes(['avoid' => ['milk', 'gluten']]), 'name'));
        // An allergen no dish has leaves everything in.
        $this->assertCount(2, $this->dishes(['avoid' => ['peanuts']]));
    }

    #[Test]
    public function only_known_allergen_codes_are_accepted(): void
    {
        $this->getJson('/api/v1/customer/search?'.http_build_query(['q' => 'burger', 'lat' => self::GOMBE[0], 'lng' => self::GOMBE[1], 'avoid' => ["milk'}"]]))
            ->assertStatus(422);
    }
}
