<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Cities\AdminCityScope;
use App\Domain\Accounts\AdminRole;
use App\Models\Branch;
use App\Models\City;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The admin console's frame (portal redesign, Dec 2026): menu counts,
 * status, cities, and the top bar's search, each only within what the
 * person may open.
 */
final class AdminShellTest extends TestCase
{
    use RefreshDatabase;

    private City $kinshasa;

    private City $lubumbashi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Cache::flush();

        $this->kinshasa = City::query()->where('is_default', true)->firstOrFail();
        $this->lubumbashi = City::factory()->create(['name' => 'Lubumbashi', 'timezone' => 'Africa/Lubumbashi']);

        foreach (['Kin' => $this->kinshasa, 'Lubum' => $this->lubumbashi] as $name => $city) {
            $restaurant = Restaurant::factory()->create(['name' => "Grill {$name}", 'city_id' => $city->id]);
            $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'city_id' => $city->id]);
            Order::factory()->ready()->create(['branch_id' => $branch->id, 'reference' => "TL-{$name}1"]);
        }
    }

    #[Test]
    public function the_frame_lists_every_city_and_the_platform_state(): void
    {
        $data = $this->actingAs(User::factory()->admin()->create())->getJson('/api/v1/admin/shell')->assertOk()->json('data');

        $this->assertSame(['Kinshasa', 'Lubumbashi'], array_column($data['cities'], 'name'));
        $this->assertNull($data['city']);
        $this->assertTrue($data['all_cities_allowed']);
        $this->assertSame('operational', $data['status']);
        $this->assertIsArray($data['badges']);
    }

    #[Test]
    public function a_city_manager_gets_only_their_city(): void
    {
        $manager = User::factory()->adminWith(AdminRole::CityManager)->create();
        app(AdminCityScope::class)->limit($manager, [(int) $this->lubumbashi->id], null);

        $data = $this->actingAs($manager)->getJson('/api/v1/admin/shell')->assertOk()->json('data');
        $this->assertSame(['Lubumbashi'], array_column($data['cities'], 'name'));
        $this->assertSame($this->lubumbashi->public_id, $data['city']);
        $this->assertFalse($data['all_cities_allowed']);

        // The search stays in the city too.
        $found = $this->actingAs($manager)->getJson('/api/v1/admin/search?q=Grill')->assertOk()->json('data.restaurants');
        $this->assertSame(['Grill Lubum'], array_column($found, 'name'));
    }

    #[Test]
    public function the_search_finds_orders_and_restaurants(): void
    {
        $admin = User::factory()->admin()->create();

        $orders = $this->actingAs($admin)->getJson('/api/v1/admin/search?q=TL-Kin')->assertOk()->json('data.orders');
        $this->assertSame(['TL-Kin1'], array_column($orders, 'reference'));

        $this->actingAs($admin)->getJson('/api/v1/admin/search?q=x')->assertUnprocessable();
    }

    #[Test]
    public function only_administrators_may_read_it(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/shell')->assertForbidden();
    }
}
