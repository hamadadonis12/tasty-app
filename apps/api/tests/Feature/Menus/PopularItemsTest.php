<?php

declare(strict_types=1);

namespace Tests\Feature\Menus;

use App\Domain\Menus\Availability;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The "Popular" section of a menu (HungerStation plan R4):
 * `popular_item_ids`, up to six of the branch's most ordered dishes over the
 * last 30 days that can be ordered now.
 */
final class PopularItemsTest extends TestCase
{
    use RefreshDatabase;

    private const GOMBE = [-4.3167, 15.3000];

    private Branch $branch;

    /** @var array<string, MenuItem> */
    private array $dishes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'lat' => self::GOMBE[0], 'lng' => self::GOMBE[1]]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '23:00:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'] as $name) {
            $this->dishes[$name] = MenuItem::factory()->create(['menu_category_id' => $category->id, 'name' => 'Dish '.$name]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> */
    private function popular(): array
    {
        return $this->getJson('/api/v1/customer/branches/'.$this->branch->public_id.'/menu?lat='.self::GOMBE[0].'&lng='.self::GOMBE[1])
            ->assertOk()->json('data.popular_item_ids');
    }

    /** @param  array<string, int>  $lines  dish => quantity */
    private function order(array $lines, ?Branch $branch = null, OrderStatus $status = OrderStatus::Delivered, ?Carbon $placedAt = null): void
    {
        $order = Order::factory()->create([
            'branch_id' => ($branch ?? $this->branch)->id,
            'status' => $status,
            'placed_at' => $placedAt ?? now()->subDays(2),
        ]);

        foreach ($lines as $dish => $quantity) {
            OrderItem::factory()->create([
                'order_id' => $order->id,
                'menu_item_id' => $this->dishes[$dish]->id,
                'name' => 'Dish '.$dish,
                'quantity' => $quantity,
            ]);
        }
    }

    /** @param  list<string>  $names */
    private function ids(array $names): array
    {
        return array_map(fn (string $name): string => (string) $this->dishes[$name]->public_id, $names);
    }

    #[Test]
    public function with_no_orders_there_is_no_popular_section(): void
    {
        $this->assertSame([], $this->popular());
    }

    #[Test]
    public function the_six_most_ordered_dishes_that_can_be_ordered_come_first(): void
    {
        foreach (range(1, 5) as $_) {
            $this->order(['A' => 1]);
        }
        foreach (range(1, 4) as $_) {
            $this->order(['B' => 1, 'F' => 1]);
        }
        // C and D are in three orders each; C sold more portions.
        $this->order(['C' => 10, 'D' => 1]);
        $this->order(['C' => 1, 'D' => 1]);
        $this->order(['C' => 1, 'D' => 1]);
        $this->order(['E' => 1]);
        $this->order(['E' => 1, 'G' => 1]);

        // Not counted: a cancelled order, an order from before the last 30
        // days, and another branch's orders.
        $this->order(['H' => 20], status: OrderStatus::Cancelled);
        $this->order(['H' => 1], placedAt: now()->subDays(31));
        $other = Branch::factory()->create(['restaurant_id' => $this->branch->restaurant_id]);
        foreach (range(1, 6) as $_) {
            $this->order(['H' => 1], $other);
        }

        // F is sold out here: it drops out and G takes the sixth place.
        BranchMenuItem::create([
            'branch_id' => $this->branch->id,
            'menu_item_id' => $this->dishes['F']->id,
            'availability' => Availability::OutOfStockUntilOpen,
        ]);

        $this->assertSame($this->ids(['A', 'B', 'C', 'D', 'E', 'G']), $this->popular());
    }

    #[Test]
    public function the_ranking_is_kept_for_an_hour(): void
    {
        $this->order(['A' => 1]);
        $this->assertSame($this->ids(['A']), $this->popular());

        $this->order(['B' => 1]);
        $this->order(['B' => 1]);
        $this->travel(30)->minutes();
        $this->assertSame($this->ids(['A']), $this->popular());

        $this->travel(31)->minutes();
        $this->assertSame($this->ids(['B', 'A']), $this->popular());
    }
}
