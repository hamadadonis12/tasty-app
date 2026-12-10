<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\City;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Days start at midnight in the city they are about (audit G-117).
 *
 * Lubumbashi keeps UTC+2, Kinshasa UTC+1. At 22:30 UTC on 3 December it is
 * already 4 December in Lubumbashi and still 3 December in Kinshasa, so a
 * report, a dashboard or a driver's "today" that used Kinshasa's clock for
 * everyone puts a Lubumbashi order on the wrong day.
 */
final class CityClockTest extends TestCase
{
    use RefreshDatabase;

    private City $lubumbashi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 22:30:00', 'UTC'));
        $this->lubumbashi = City::create([
            'code' => 'lubumbashi', 'name' => 'Lubumbashi', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function a_drivers_today_starts_at_midnight_in_their_own_city(): void
    {
        $there = Driver::factory()->approved()->create(['city_id' => $this->lubumbashi->id]);
        $here = Driver::factory()->approved()->create();

        // Midnight in Lubumbashi was half an hour ago; in Kinshasa, 23 hours ago.
        $this->actingAs($there->user)->getJson('/api/v1/driver/earnings?period=today')
            ->assertOk()->assertJsonPath('data.since', '2026-12-03T22:00:00+00:00');
        $this->actingAs($here->user)->getJson('/api/v1/driver/earnings?period=today')
            ->assertOk()->assertJsonPath('data.since', '2026-12-02T23:00:00+00:00');
    }

    #[Test]
    public function an_owners_report_puts_orders_on_the_branchs_own_calendar(): void
    {
        $restaurant = Restaurant::factory()->create(['city_id' => $this->lubumbashi->id]);
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'timezone' => null]);
        $owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id]);

        // Half past midnight on 4 December, Lubumbashi time.
        Order::factory()->status(OrderStatus::Delivered)->create(['branch_id' => $branch->id, 'placed_at' => now(), 'delivered_at' => now()]);

        $report = $this->actingAs($owner)
            ->getJson("/api/v1/owner/branches/{$branch->public_id}/reports?from=2026-12-04&to=2026-12-04")
            ->assertOk()
            ->assertJsonPath('data.orders_placed', 1)
            ->assertJsonPath('data.from', '2026-12-04T00:00:00+02:00');

        $this->assertSame([['date' => '2026-12-04', 'orders' => 1, 'delivered' => 1]], array_map(
            fn (array $day): array => ['date' => $day['date'], 'orders' => $day['orders'], 'delivered' => $day['delivered']],
            $report->json('data.daily'),
        ));

        // The day before, on that calendar, had nothing.
        $this->actingAs($owner)
            ->getJson("/api/v1/owner/branches/{$branch->public_id}/reports?from=2026-12-03&to=2026-12-03")
            ->assertOk()->assertJsonPath('data.orders_placed', 0);
    }

    #[Test]
    public function the_admin_dashboard_counts_days_in_the_chosen_city(): void
    {
        $admin = User::factory()->admin()->create();

        $lubumbashi = $this->actingAs($admin)->getJson("/api/v1/admin/dashboard?city_id={$this->lubumbashi->public_id}")->assertOk();
        $this->assertSame('2026-12-04', collect($lubumbashi->json('data.trend'))->last()['date']);

        // All cities: the default city's calendar.
        $all = $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->assertSame('2026-12-03', collect($all->json('data.trend'))->last()['date']);
    }

    #[Test]
    public function delivered_today_on_the_dashboard_starts_at_the_citys_midnight(): void
    {
        $admin = User::factory()->admin()->create();
        $restaurant = Restaurant::factory()->create(['city_id' => $this->lubumbashi->id]);
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);

        // 22:10 UTC is ten past midnight on the 4th in Lubumbashi: today.
        // 21:50 UTC is ten to midnight on the 3rd there: yesterday.
        foreach (['2026-12-03 22:10:00', '2026-12-03 21:50:00'] as $at) {
            Order::factory()->status(OrderStatus::Delivered)->create([
                'branch_id' => $branch->id,
                'placed_at' => Carbon::parse($at, 'UTC')->subHour(),
                'delivered_at' => Carbon::parse($at, 'UTC'),
            ]);
        }

        $this->actingAs($admin)->getJson("/api/v1/admin/dashboard?city_id={$this->lubumbashi->public_id}")
            ->assertOk()->assertJsonPath('data.orders.delivered_today', 1);
    }
}
