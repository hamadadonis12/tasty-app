<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Domain\Providers\H3Index;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The delivery fee on each restaurant row and on the menu header
 * (HungerStation plan F3, R2, R5): the amount checkout charges for the
 * customer's address, and the logo and cover links (plan §6).
 */
final class RestaurantRowFeesTest extends TestCase
{
    use RefreshDatabase;

    private const GOMBE = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $dish;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'UTC'));

        $h3 = app(H3Index::class);
        $zone = DeliveryZone::create(['name' => 'Gombe', 'active' => true]);
        foreach ($h3->gridDisk($h3->latLngToCell(self::GOMBE[0], self::GOMBE[1], $this->resolution()), 3) as $cell) {
            DeliveryZoneCell::create(['delivery_zone_id' => $zone->id, 'h3_cell' => $cell]);
        }

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create([
            'restaurant_id' => $restaurant->id,
            'delivery_zone_id' => $zone->id,
            'lat' => self::GOMBE[0],
            'lng' => self::GOMBE[1],
        ]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '23:00:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->dish = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function resolution(): int
    {
        return (int) config('dispatch.h3.resolution');
    }

    /** The centre of a cell two rings from the branch: same zone, further away. */
    private function twoRingsAway(): array
    {
        $h3 = app(H3Index::class);
        $ring = $h3->gridRing((string) $this->branch->fresh()->h3_cell, 2);

        return $h3->cellToLatLng($ring[0]);
    }

    /** @return array<string, mixed> the branch's row in the restaurant list for a point */
    private function row(array $point): array
    {
        $rows = $this->getJson('/api/v1/customer/restaurants?lat='.$point[0].'&lng='.$point[1])
            ->assertOk()->json('data.restaurants');

        return collect($rows)->firstWhere('branch_id', $this->branch->public_id);
    }

    /** @return array<string, mixed> what cart/validate quotes for this point */
    private function quote(array $point): array
    {
        return $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'lat' => $point[0],
            'lng' => $point[1],
            'lines' => [['item_id' => $this->dish->public_id, 'quantity' => 1]],
        ])->assertOk()->json('data');
    }

    #[Test]
    public function each_row_carries_the_fee_checkout_charges_at_that_address(): void
    {
        DeliveryFeeRule::create([
            'name' => 'Gombe bands',
            'delivery_zone_id' => $this->branch->delivery_zone_id,
            'base_fee_centimes' => 0,
            'per_ring_centimes' => 0,
            'distance_bands' => [
                ['up_to_rings' => 0, 'fee_centimes' => 100000],
                ['up_to_rings' => 1, 'fee_centimes' => 150000],
                ['up_to_rings' => 50, 'fee_centimes' => 250000],
            ],
            'small_order_threshold_centimes' => 2000000,
            'small_order_fee_centimes' => 50000,
        ]);
        // Another zone's rule and the default are not this branch's.
        DeliveryFeeRule::create(['name' => 'Default', 'base_fee_centimes' => 900000, 'per_ring_centimes' => 0]);

        $near = $this->row(self::GOMBE);
        $far = $this->row($this->twoRingsAway());

        $this->assertSame(100000, $near['delivery_fee_centimes']);
        $this->assertSame(250000, $far['delivery_fee_centimes']);
        $this->assertSame($this->quote(self::GOMBE)['delivery_fee_centimes'], $near['delivery_fee_centimes']);
        $this->assertSame($this->quote($this->twoRingsAway())['delivery_fee_centimes'], $far['delivery_fee_centimes']);

        // Under 20 000 FC the quote adds a small-order fee.
        $this->assertSame(2000000, $near['small_order_threshold_centimes']);
        $this->assertSame(50000, $this->quote(self::GOMBE)['small_order_fee_centimes']);
        // No rule makes delivery free above an amount.
        $this->assertArrayHasKey('free_delivery_over_centimes', $near);
        $this->assertNull($near['free_delivery_over_centimes']);
    }

    #[Test]
    public function with_no_rule_the_row_shows_the_configured_fee_and_no_threshold(): void
    {
        $far = $this->twoRingsAway();
        $row = $this->row($far);

        $this->assertSame(min(
            (int) config('orders.delivery_fee_base_centimes') + 2 * (int) config('orders.delivery_fee_per_ring_centimes'),
            (int) config('orders.delivery_fee_max_centimes'),
        ), $row['delivery_fee_centimes']);
        $this->assertSame($this->quote($far)['delivery_fee_centimes'], $row['delivery_fee_centimes']);
        $this->assertNull($row['small_order_threshold_centimes']);
        $this->assertNull($row['free_delivery_over_centimes']);
    }

    #[Test]
    public function a_threshold_without_a_small_order_fee_is_not_shown(): void
    {
        DeliveryFeeRule::create([
            'name' => 'Default', 'base_fee_centimes' => 200000, 'per_ring_centimes' => 0,
            'small_order_threshold_centimes' => 2000000, 'small_order_fee_centimes' => null,
        ]);

        $row = $this->row(self::GOMBE);

        $this->assertSame(200000, $row['delivery_fee_centimes']);
        $this->assertNull($row['small_order_threshold_centimes']);
    }

    #[Test]
    public function the_menu_header_has_the_same_fee_for_the_customers_point(): void
    {
        DeliveryFeeRule::create([
            'name' => 'Gombe bands',
            'delivery_zone_id' => $this->branch->delivery_zone_id,
            'base_fee_centimes' => 0,
            'per_ring_centimes' => 0,
            'distance_bands' => [['up_to_rings' => 0, 'fee_centimes' => 100000], ['up_to_rings' => 50, 'fee_centimes' => 250000]],
            'small_order_threshold_centimes' => 2000000,
            'small_order_fee_centimes' => 50000,
        ]);
        $far = $this->twoRingsAway();

        $branch = $this->getJson('/api/v1/customer/branches/'.$this->branch->public_id.'/menu?lat='.$far[0].'&lng='.$far[1])
            ->assertOk()->json('data.branch');

        $this->assertSame(250000, $branch['delivery_fee_centimes']);
        $this->assertSame($this->row($far)['delivery_fee_centimes'], $branch['delivery_fee_centimes']);
        $this->assertSame(2000000, $branch['small_order_threshold_centimes']);
        $this->assertNull($branch['free_delivery_over_centimes']);
        // The "from" fee next door is still there for older apps.
        $this->assertSame(100000, $branch['delivery_fee_from_centimes']);
    }

    #[Test]
    public function logo_and_cover_are_https_links_or_null(): void
    {
        $restaurant = $this->branch->restaurant;
        $restaurant->forceFill([
            'logo_path' => 'https://cdn.example.test/burger-lab/logo.png',
            'cover_path' => 'http://cdn.example.test/burger-lab/cover.jpg',
        ])->save();

        $row = $this->row(self::GOMBE);
        $this->assertSame('https://cdn.example.test/burger-lab/logo.png', $row['logo_url']);
        // Never a plain-http link.
        $this->assertNull($row['cover_url']);

        $menu = $this->getJson('/api/v1/customer/branches/'.$this->branch->public_id.'/menu?lat='.self::GOMBE[0].'&lng='.self::GOMBE[1])
            ->assertOk()->json('data.restaurant');
        $this->assertSame('https://cdn.example.test/burger-lab/logo.png', $menu['logo_url']);
        $this->assertNull($menu['cover_url']);

        // A path on the picture disk becomes a link only when served over https.
        config(['filesystems.disks.menu_images.url' => 'https://images.example.test']);
        Storage::forgetDisk('menu_images');
        $restaurant->forceFill(['logo_path' => null, 'cover_path' => 'restaurants/cover.jpg'])->save();
        Cache::flush();
        $row = $this->row(self::GOMBE);
        $this->assertNull($row['logo_url']);
        $this->assertSame('https://images.example.test/restaurants/cover.jpg', $row['cover_url']);
    }
}
