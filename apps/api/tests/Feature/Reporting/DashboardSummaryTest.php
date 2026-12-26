<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Application\Dispatch\DispatchService;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\OfferReview;
use App\Models\Branch;
use App\Models\DeliveryZone;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderRating;
use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GET /admin/dashboard/summary: the operations home of the admin console
 * (admin design close-out). Today against the same weekday last week, up to
 * the same time of day, on Kinshasa's clock.
 */
final class DashboardSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Wednesday 9 December, 12:00 in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-09 11:00:00', 'UTC'));

        $this->admin = User::factory()->admin()->create();
        $this->branch = Branch::factory()->create(['timezone' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function it_compares_today_with_the_same_weekday_last_week_up_to_the_same_hour(): void
    {
        // Today: one delivered in 30 minutes, one still placed, one cancelled.
        Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $this->branch->id, 'placed_at' => '2026-12-09 08:30:00', 'delivered_at' => '2026-12-09 09:00:00',
        ]);
        Order::factory()->create(['branch_id' => $this->branch->id, 'placed_at' => '2026-12-09 10:10:00']);
        Order::factory()->status(OrderStatus::Cancelled)->create([
            'branch_id' => $this->branch->id, 'placed_at' => '2026-12-09 10:20:00', 'cancelled_at' => '2026-12-09 10:25:00',
        ]);
        // Last Wednesday: one in the morning, one in the afternoon (after
        // "now", so not in the totals, but in the hour chart).
        Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $this->branch->id, 'placed_at' => '2026-12-02 09:00:00', 'delivered_at' => '2026-12-02 09:40:00',
        ]);
        Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $this->branch->id, 'placed_at' => '2026-12-02 15:00:00', 'delivered_at' => '2026-12-02 15:20:00',
        ]);

        $data = $this->actingAs($this->admin)->getJson('/api/v1/admin/dashboard/summary')
            ->assertOk()
            ->json('data');

        $this->assertSame('CDF', $data['currency']);
        $this->assertSame(3, $data['today']['orders']);
        $this->assertSame(2 * 1100000, $data['today']['gmv_minor'], 'cancelled orders are not order value');
        $this->assertSame(1, $data['today']['delivered']);
        $this->assertSame(1, $data['today']['cancelled']);
        $this->assertSame(30, $data['today']['average_delivery_minutes']);

        $this->assertSame(1, $data['same_day_last_week']['orders']);
        $this->assertSame(40, $data['same_day_last_week']['average_delivery_minutes']);

        // Today stops at the current hour (noon in Kinshasa); last week is the whole day.
        $this->assertCount(13, $data['by_hour']['today']);
        $this->assertSame(1, $data['by_hour']['today'][9]['orders']);
        $this->assertSame(2, $data['by_hour']['today'][11]['orders']);
        $this->assertCount(24, $data['by_hour']['same_day_last_week']);
        $this->assertSame(1, $data['by_hour']['same_day_last_week'][10]['orders']);
        $this->assertSame(1, $data['by_hour']['same_day_last_week'][16]['orders']);

        $this->assertSame(1, $data['live']['active_orders']);
    }

    #[Test]
    public function an_empty_day_has_no_average_rather_than_zero_minutes(): void
    {
        $data = $this->actingAs($this->admin)->getJson('/api/v1/admin/dashboard/summary')->assertOk()->json('data');

        $this->assertSame(0, $data['today']['orders']);
        $this->assertNull($data['today']['average_delivery_minutes']);
        $this->assertSame([], $data['late_orders']);
    }

    #[Test]
    public function it_counts_the_queues_waiting_for_a_decision(): void
    {
        Offer::factory()->create(['review_status' => OfferReview::Pending]);
        Offer::factory()->create();
        SupportCase::factory()->create(['status' => 'open']);

        $reported = OrderRating::factory()->create(['comment' => 'Rude', 'reported_at' => now()->subHour()]);
        // Reported, then kept by an administrator: no longer waiting.
        OrderRating::factory()->create([
            'comment' => 'Fine', 'reported_at' => now()->subHours(3), 'moderated_at' => now()->subHours(2), 'moderated_by' => $this->admin->id,
        ]);

        $data = $this->actingAs($this->admin)->getJson('/api/v1/admin/dashboard/summary')->assertOk()->json('data');

        $this->assertSame(1, $data['queues']['offers_to_review']);
        $this->assertSame(1, $data['queues']['reported_reviews']);
        $this->assertSame(1, $data['support']['open_cases']);

        // The reported-reviews queue on the ratings page agrees, and keeping
        // the review takes it off.
        $this->getJson('/api/v1/admin/ratings?reported=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reported->public_id);

        $this->postJson("/api/v1/admin/ratings/{$reported->public_id}/moderation", ['status' => 'published'])->assertOk();

        $this->getJson('/api/v1/admin/ratings?reported=1')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function report_p3_a_ready_order_with_no_driver_is_listed_for_operations(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        $this->travel((int) config('dispatch.no_driver_alert_minutes') + 1)->minutes();
        $this->artisan('deliveries:escalate')->assertSuccessful();

        $data = $this->actingAs($this->admin)->getJson('/api/v1/admin/dashboard/summary')->assertOk()->json('data');

        $this->assertSame(1, $data['live']['escalated']);
        $this->assertSame($delivery->public_id, $data['escalated'][0]['delivery_id']);
        $this->assertSame('no_driver', $data['escalated'][0]['reason']);
    }

    #[Test]
    public function it_gives_zones_top_restaurants_and_yesterday(): void
    {
        $zone = DeliveryZone::factory()->create(['name' => 'Gombe', 'city_id' => $this->branch->city_id]);
        $this->branch->update(['delivery_zone_id' => $zone->id]);

        // Today: one delivered on time, one late, one live.
        Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $this->branch->id, 'placed_at' => '2026-12-09 08:30:00', 'delivered_at' => '2026-12-09 09:00:00', 'promised_arrival_at' => '2026-12-09 09:10:00',
        ]);
        Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $this->branch->id, 'placed_at' => '2026-12-09 09:00:00', 'delivered_at' => '2026-12-09 10:00:00', 'promised_arrival_at' => '2026-12-09 09:40:00',
        ]);
        Order::factory()->create(['branch_id' => $this->branch->id, 'placed_at' => '2026-12-09 10:30:00']);
        // Yesterday: one.
        Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $this->branch->id, 'placed_at' => '2026-12-08 18:00:00', 'delivered_at' => '2026-12-08 18:30:00',
        ]);

        $data = $this->actingAs($this->admin)->getJson('/api/v1/admin/dashboard/summary')->assertOk()->json('data');

        $this->assertSame('today', $data['day']);
        $this->assertSame([['zone' => 'Gombe', 'live' => 1, 'delivery_minutes' => 45, 'on_time_percent' => 50]], $data['zones']);
        $this->assertSame(3, $data['top_restaurants'][0]['orders']);
        $this->assertSame('Gombe', $data['top_restaurants'][0]['zone']);
        $this->assertSame(['count' => 0, 'amount_minor' => 0, 'oldest_minutes' => null], $data['refunds_waiting']);
        // The hour chart carries sales and delivery time too.
        $nine = collect($data['by_hour']['today'])->firstWhere('hour', 9);
        $this->assertSame(1, $nine['orders']);
        $this->assertSame(1100000, $nine['gmv_minor']);
        // Delivered at 10:00 on Kinshasa's clock, in 30 minutes.
        $this->assertSame(30, collect($data['by_hour']['today'])->firstWhere('hour', 10)['delivery_minutes']);

        $before = $this->actingAs($this->admin)->getJson('/api/v1/admin/dashboard/summary?day=yesterday')->assertOk()->json('data');
        $this->assertSame('yesterday', $before['day']);
        $this->assertSame(1, $before['today']['orders']);
        $this->assertCount(24, $before['by_hour']['today']);
    }

    #[Test]
    public function it_needs_the_dashboard_permission(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)->getJson('/api/v1/admin/dashboard/summary')->assertForbidden();
    }
}
