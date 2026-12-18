<?php

declare(strict_types=1);

namespace Tests\Feature\Growth;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The figures on the admin Growth page: new customers per month (admin design 2027). */
final class AdminGrowthSummaryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function new_customers_are_counted_per_month_for_six_months(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15));
        Customer::factory()->count(2)->create(['created_at' => now()->subDays(2), 'heard_from' => 'friend']);
        Customer::factory()->create(['created_at' => now()->subDays(2)]);
        Customer::factory()->count(2)->create(['created_at' => now()->subMonth()]);
        Customer::factory()->create(['created_at' => now()->subMonths(8)]);

        $summary = $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/v1/admin/referrals')
            ->assertOk()
            ->json('meta.summary');

        $this->assertCount(6, $summary['months']);
        $this->assertSame('2026-12', $summary['months'][5]['month']);
        $this->assertSame(3, $summary['new_this_month']);
        $this->assertSame(2, $summary['new_last_month']);
        $this->assertSame(0, $summary['referred_this_month']);
        $this->assertSame(0, $summary['points_given']);
        $this->assertSame([['source' => 'friend', 'customers' => 2]], $summary['heard_from']);
    }
}
