<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\City;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The business figures page (tracker G-82, G-74).
 */
final class BusinessAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();
        // Noon in Kinshasa, so "today" is the same day in UTC.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 11:00:00', 'UTC'));
    }

    private function order(Branch $branch, Customer $customer, string $status, string $at, array $extra = []): Order
    {
        $placed = CarbonImmutable::parse($at, 'Africa/Kinshasa')->utc();

        return Order::factory()->create($extra + [
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::from($status),
            'created_at' => $placed,
            'placed_at' => $placed,
            'delivered_at' => $status === 'delivered' ? $placed->addMinutes(40) : null,
            'cancelled_at' => $status === 'cancelled' ? $placed->addMinutes(5) : null,
        ]);
    }

    #[Test]
    public function the_figures_add_up_for_a_period(): void
    {
        $chez = Branch::factory()->create(['restaurant_id' => Restaurant::factory()->create(['name' => 'Chez Mama'])->id]);
        $grill = Branch::factory()->create(['restaurant_id' => Restaurant::factory()->create(['name' => 'Grill'])->id]);
        $old = Customer::factory()->create();
        $new = Customer::factory()->create();
        $grills = DB::table('cuisines')->insertGetId(['public_id' => (string) Str::uuid(), 'code' => 'test_grills', 'name_en' => 'Grills', 'name_fr' => 'Grillades', 'position' => 99]);
        DB::table('restaurant_cuisines')->insert(['restaurant_id' => $chez->getAttribute('restaurant_id'), 'cuisine_id' => $grills]);

        // Before the period: makes $old a returning customer.
        $this->order($chez, $old, 'delivered', '2026-11-01 12:00');

        $this->order($chez, $old, 'delivered', '2026-12-06 12:00', ['total_centimes' => 1000000]);
        $this->order($chez, $new, 'delivered', '2026-12-06 13:00', ['total_centimes' => 2000000]);
        $this->order($grill, $new, 'delivered', '2026-12-07 13:00', ['total_centimes' => 500, 'currency' => 'USD', 'delivered_at' => null]);
        $this->order($grill, $new, 'cancelled', '2026-12-08 09:00', ['cancellation_code' => 'no_driver']);
        $this->order($grill, $old, 'cancelled', '2026-12-08 09:30');
        $this->order($grill, $old, 'placed', '2026-12-08 10:00');

        $data = $this->actingAs($this->admin)
            ->withHeader('Accept-Language', 'en')
            ->getJson('/api/v1/admin/analytics?from=2026-12-06&to=2026-12-08')
            ->assertOk()
            ->json('data');

        $this->assertSame(['from' => '2026-12-06', 'to' => '2026-12-08', 'days' => 3], array_intersect_key($data['period'], array_flip(['from', 'to', 'days'])));
        $this->assertSame(['orders' => 6, 'delivered' => 3, 'cancelled' => 2, 'other' => 1, 'delivered_percent' => 50, 'cancelled_percent' => 33], $data['totals']);
        $this->assertSame([
            ['date' => '2026-12-06', 'orders' => 2, 'delivered' => 2, 'cancelled' => 0],
            ['date' => '2026-12-07', 'orders' => 1, 'delivered' => 1, 'cancelled' => 0],
            ['date' => '2026-12-08', 'orders' => 3, 'delivered' => 0, 'cancelled' => 2],
        ], $data['per_day']);

        // Never added up across currencies.
        $this->assertSame([
            ['currency' => 'CDF', 'orders' => 2, 'total_centimes' => 3000000, 'average_centimes' => 1500000],
            ['currency' => 'USD', 'orders' => 1, 'total_centimes' => 500, 'average_centimes' => 500],
        ], $data['average_order_value']);

        $this->assertSame(['ordered' => 2, 'new' => 1, 'returning' => 1, 'new_percent' => 50], $data['customers']);

        $this->assertSame('Chez Mama', $data['top_restaurants'][0]['name']);
        $this->assertSame(2, $data['top_restaurants'][0]['delivered']);

        // Sales by cuisine: only Chez Mama has one, two delivered orders.
        $this->assertSame('Grills', $data['by_cuisine'][0]['name']);
        $this->assertSame(2, $data['by_cuisine'][0]['delivered']);
        $this->assertSame([['currency' => 'CDF', 'total_centimes' => 3000000]], $data['by_cuisine'][0]['sales']);

        // Two CDF delivered orders, each 40 minutes from order to door; the
        // USD one has no delivery time recorded.
        $this->assertSame(['orders' => 2, 'average_minutes' => 40, 'quick_minutes' => 45, 'quick_percent' => 100], $data['delivery_time']);

        $this->assertSame('no_driver', $data['cancellation_reasons'][0]['code']);
        $this->assertSame('No driver was available', $data['cancellation_reasons'][0]['label']);
        $this->assertSame(50, $data['cancellation_reasons'][0]['percent']);
        $this->assertSame('No reason recorded', $data['cancellation_reasons'][1]['label']);
    }

    #[Test]
    public function one_city_counts_only_the_orders_cooked_there(): void
    {
        $lubumbashi = City::create([
            'public_id' => (string) Str::uuid(), 'code' => 'lubumbashi', 'name' => 'Lubumbashi', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF', 'active' => true, 'is_default' => false,
        ]);
        $there = Branch::factory()->create(['city_id' => $lubumbashi->id]);
        $customer = Customer::factory()->create();
        $this->order($there, $customer, 'delivered', '2026-12-08 08:00');
        $this->order(Branch::factory()->create(), $customer, 'delivered', '2026-12-08 08:00');

        $this->actingAs($this->admin)
            ->getJson("/api/v1/admin/analytics?city_id={$lubumbashi->public_id}")
            ->assertOk()
            ->assertJsonPath('data.period.city.name', 'Lubumbashi')
            ->assertJsonPath('data.period.days', 30)
            ->assertJsonPath('data.totals.orders', 1);
    }

    #[Test]
    public function the_period_is_at_most_a_year_and_the_page_needs_reporting_rights(): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/admin/analytics?from=2025-01-01&to=2026-12-08')->assertStatus(422);
        $this->actingAs(User::factory()->owner()->create())->getJson('/api/v1/admin/analytics')->assertForbidden();
    }
}
