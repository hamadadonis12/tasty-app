<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\CommissionRule;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Finance and payouts as the portal redesign draws it. */
final class FinanceBoardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_money_in_revenue_payouts_and_cash_with_drivers(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $branch = Branch::factory()->create();
        CommissionRule::factory()->create(['restaurant_id' => $branch->restaurant_id, 'percent_bps' => 1500, 'fixed_minor' => 0, 'effective_from' => now()->subYear()]);
        Order::factory()->status(OrderStatus::Delivered)->create(['branch_id' => $branch->id, 'placed_at' => now()->subHour(), 'subtotal_centimes' => 1_000_000, 'total_centimes' => 1_200_000]);
        Order::factory()->status(OrderStatus::Delivered)->create(['branch_id' => $branch->id, 'placed_at' => now()->subDays(9), 'subtotal_centimes' => 500_000, 'total_centimes' => 600_000]);
        Order::factory()->status(OrderStatus::Cancelled)->create(['branch_id' => $branch->id, 'placed_at' => now()->subHour(), 'total_centimes' => 9_999_999]);

        $driver = Driver::factory()->create();
        DB::table('driver_cash_entries')->insert([
            'public_id' => (string) Str::uuid(), 'driver_id' => $driver->id, 'kind' => 'collected', 'amount_minor' => 4_800_000, 'currency' => 'CDF',
            'occurred_at' => now()->subDays(3), 'created_at' => now(),
        ]);
        DB::table('settlement_statements')->insert([
            'public_id' => (string) Str::uuid(), 'number' => 'ST-1', 'party_type' => 'restaurant', 'restaurant_id' => $branch->restaurant_id, 'currency' => 'CDF', 'city_id' => (int) $branch->city_id,
            'period_start' => now()->subWeek(), 'period_end' => now(), 'status' => 'issued', 'net_minor' => 850_000, 'gross_minor' => 1_000_000,
            'commission_minor' => 150_000, 'adjustments_minor' => 0, 'line_count' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->actingAs($admin)->getJson('/api/v1/admin/finance/board')->assertOk()->json('data');

        $this->assertSame(1_200_000, $data['money_in_minor']);
        $this->assertSame(600_000, $data['money_in_before_minor']);
        $this->assertSame(150_000, $data['revenue_minor']);
        $this->assertCount(7, $data['by_day']);
        $this->assertSame(1_050_000, $data['by_day'][6]['owed_minor']);
        $this->assertSame(850_000, $data['to_pay_minor']);
        $this->assertSame(1, $data['payout_runs'][0]['statements']);
        $this->assertSame(4_800_000, $data['cash']['held_minor']);
        $this->assertSame(1, $data['cash']['over_hours']);
        $this->assertSame($driver->public_id, $data['cash']['longest'][0]['driver_id']);

        $this->assertSame('month', $this->actingAs($admin)->getJson('/api/v1/admin/finance/board?period=month')->json('data.period'));
    }
}
