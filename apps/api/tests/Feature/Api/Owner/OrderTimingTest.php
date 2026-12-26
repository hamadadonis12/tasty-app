<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Owner;

use App\Application\Orders\PreparationSuggestion;
use App\Domain\Orders\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The kitchen's times on the restaurant portal: "Ready by" and the
 * promised time on each order, and a suggested preparation time on a new
 * order from how long the branch really took on similar ones.
 */
final class OrderTimingTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->buildShop();
        Cache::flush();
        // 12:30 in Kinshasa.
        Carbon::setTestNow(Carbon::parse('2026-12-20 11:30:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(array $attributes, int $items = 1): Order
    {
        $order = Order::factory()->create($attributes + [
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'customer_address_id' => $this->address->id,
            'currency' => 'CDF',
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'menu_item_id' => $this->dish->id, 'quantity' => $items]);

        return $order;
    }

    /** @param list<int> $minutes */
    private function history(array $minutes, int $items = 1): void
    {
        foreach ($minutes as $i => $taken) {
            // The same hour of the day, on earlier days.
            $accepted = now()->subDays($i + 1);
            $this->order([
                'status' => OrderStatus::Delivered,
                'placed_at' => $accepted->copy()->subMinute(),
                'accepted_at' => $accepted,
                'ready_at' => $accepted->copy()->addMinutes($taken),
                'delivered_at' => $accepted->copy()->addMinutes($taken + 20),
            ], $items);
        }
    }

    private function live(): array
    {
        return $this->actingAs($this->owner)
            ->getJson("/api/v1/owner/branches/{$this->branch->public_id}/orders?live=1")
            ->assertOk()
            ->json('data');
    }

    #[Test]
    public function a_new_order_suggests_the_middle_time_of_similar_orders(): void
    {
        // One forgotten ticket (95) and one typo (300) do not pull it up.
        $this->history([14, 16, 17, 18, 18, 19, 20, 21, 22, 95, 300]);
        $new = $this->order(['status' => OrderStatus::Placed, 'placed_at' => now()]);

        $row = collect($this->live())->firstWhere('id', $new->public_id);

        $this->assertSame(19, $row['suggested_preparation_minutes']);
    }

    #[Test]
    public function too_few_similar_orders_suggest_nothing_and_a_bigger_order_is_compared_with_bigger_ones(): void
    {
        $this->history([15, 15, 15, 15, 15, 15, 15, 15, 15]);
        $new = $this->order(['status' => OrderStatus::Placed, 'placed_at' => now()]);
        $this->assertNull(collect($this->live())->firstWhere('id', $new->public_id)['suggested_preparation_minutes']);

        // Ten small orders now, but the new one has 6 items.
        $this->history(array_fill(0, 10, 15));
        Cache::flush();
        $big = $this->order(['status' => OrderStatus::Placed, 'placed_at' => now()], 6);
        $this->assertNull(collect($this->live())->firstWhere('id', $big->public_id)['suggested_preparation_minutes']);
        $this->assertSame(PreparationSuggestion::sizeOf(1), 'small');
    }

    #[Test]
    public function a_suggestion_read_back_from_the_cache_as_text_is_still_a_number(): void
    {
        // Redis keeps a number as plain text and returns "15": the order list
        // used to fail with a TypeError from the second request on.
        $new = $this->order(['status' => OrderStatus::Placed, 'placed_at' => now()]);
        $hour = (int) now()->setTimezone('Africa/Kinshasa')->format('G');
        Cache::put("prep-suggestion:{$this->branch->id}:{$hour}:small", '15', 600);

        $this->assertSame(15, app(PreparationSuggestion::class)->for($new->fresh()));
        $this->assertSame(15, collect($this->live())->firstWhere('id', $new->public_id)['suggested_preparation_minutes']);
    }

    #[Test]
    public function an_accepted_order_carries_its_ready_by_and_promised_times(): void
    {
        $order = $this->order([
            'status' => OrderStatus::Preparing,
            'placed_at' => now()->subMinutes(10),
            'accepted_at' => now()->subMinutes(9),
            'preparation_minutes' => 20,
            'estimated_ready_at' => now()->addMinutes(11),
            'promised_arrival_at' => now()->addMinutes(35),
        ]);

        $row = collect($this->live())->firstWhere('id', $order->public_id);

        $this->assertSame(now()->addMinutes(11)->toIso8601String(), $row['estimated_ready_at']);
        $this->assertSame(now()->addMinutes(35)->toIso8601String(), $row['promised_arrival_at']);
        $this->assertNull($row['suggested_preparation_minutes']);
    }
}
