<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The menu, money, reviews and audit tabs of a restaurant's admin page, and a branch added by TastyLife. */
final class RestaurantDetailsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_reads_each_tab_and_adds_a_branch(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $restaurant = Restaurant::factory()->create();
        Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Pizzas']);
        MenuItem::factory()->create(['menu_category_id' => $category->id, 'name' => 'Margherita', 'price_centimes' => 1_200_000]);
        $base = "/api/v1/admin/restaurants/{$restaurant->public_id}";

        $menu = $this->actingAs($admin)->getJson("{$base}/details/menu")->assertOk()->json('data');
        $this->assertSame('Pizzas', $menu['categories'][0]['name']);
        $this->assertSame('Margherita', $menu['categories'][0]['items'][0]['name']);
        $this->assertSame([], $this->actingAs($admin)->getJson("{$base}/details/money")->assertOk()->json('data.statements'));
        $this->assertSame(0, $this->actingAs($admin)->getJson("{$base}/details/reviews")->assertOk()->json('data.count'));

        $this->actingAs($admin)->postJson("{$base}/branches", ['name' => 'Limete', 'address' => 'Avenue Kasa-Vubu', 'lat' => -4.36, 'lng' => 15.34])
            ->assertCreated()->assertJsonPath('data.name', 'Limete');
        $this->assertSame(2, Branch::query()->where('restaurant_id', $restaurant->id)->count());
        $audit = $this->actingAs($admin)->getJson("{$base}/details/audit")->assertOk()->json('data.rows');
        $this->assertSame('branch.created', $audit[0]['action']);

        $this->actingAs($admin)->getJson("{$base}/details/nope")->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson("{$base}/details/menu")->assertForbidden();
    }
}
