<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Domain\Payments\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\DriverCashEntry;
use App\Models\Payment;
use App\Models\SettlementStatement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The finance overview and its spreadsheet (close-out: finance overview).
 */
final class FinanceOverviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedMoney(): Driver
    {
        Payment::factory()->create(['status' => PaymentStatus::Succeeded, 'amount_centimes' => 1_000_000, 'succeeded_at' => now()->subDay()]);
        Payment::factory()->create([
            'status' => PaymentStatus::Refunded, 'amount_centimes' => 300_000, 'succeeded_at' => now()->subDays(2),
            'refund_required_at' => now()->subDay(), 'refunded_at' => now()->subDay(),
        ]);
        // Too old for the period.
        Payment::factory()->create(['status' => PaymentStatus::Succeeded, 'amount_centimes' => 9_999, 'succeeded_at' => now()->subDays(90)]);

        $driver = Driver::factory()->create();
        DriverCashEntry::factory()->create(['driver_id' => $driver->id, 'kind' => 'collected', 'amount_minor' => 500_000]);
        DriverCashEntry::factory()->create(['driver_id' => $driver->id, 'kind' => 'handed_in', 'amount_minor' => -200_000]);

        SettlementStatement::factory()->create(['status' => 'issued', 'gross_minor' => 800_000, 'net_minor' => 800_000]);
        SettlementStatement::factory()->create(['status' => 'paid', 'paid_at' => now()->subHour(), 'gross_minor' => 400_000, 'net_minor' => 400_000]);

        return $driver;
    }

    #[Test]
    public function the_drivers_list_shows_the_cash_each_driver_holds(): void
    {
        $driver = $this->seedMoney();

        $other = Driver::factory()->create();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/drivers/cash-held?'.http_build_query(['drivers' => [$driver->public_id, $other->public_id]]))
            ->assertOk()
            ->assertJsonPath('data', [['driver_id' => $driver->public_id, 'cash' => [['currency' => 'CDF', 'minor' => 300_000]]]]);
    }

    #[Test]
    public function the_overview_shows_money_in_and_out_payouts_and_driver_cash_by_currency(): void
    {
        $driver = $this->seedMoney();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/finance/overview')
            ->assertOk()
            ->assertJsonPath('data.money_in.mobile_money.0.amount_minor', 1_300_000)
            ->assertJsonPath('data.money_in.mobile_money.0.count', 2)
            ->assertJsonPath('data.money_in.driver_cash_collected.0.amount_minor', 500_000)
            ->assertJsonPath('data.money_in.driver_cash_handed_in.0.amount_minor', 200_000)
            ->assertJsonPath('data.money_out.refunds.0.amount_minor', 300_000)
            ->assertJsonPath('data.money_out.restaurant_payouts.0.amount_minor', 400_000)
            ->assertJsonPath('data.restaurant_payouts_due.0.amount_minor', 800_000)
            ->assertJsonPath('data.driver_cash.drivers.0.driver_id', $driver->public_id)
            ->assertJsonPath('data.driver_cash.drivers.0.held_minor', 300_000)
            ->assertJsonPath('data.driver_cash.totals.0.held_minor', 300_000);
    }

    #[Test]
    public function the_spreadsheet_has_the_same_figures_and_the_download_is_audited(): void
    {
        $this->seedMoney();

        $csv = $this->actingAs($this->admin)->get('/api/v1/admin/finance/overview.csv')->assertOk()->streamedContent();

        $this->assertStringStartsWith('section,item,currency,count,amount_minor', $csv);
        $this->assertStringContainsString('money_out,refunds,CDF,1,300000', $csv);
        $this->assertStringContainsString('restaurant_payouts_due,statements_not_paid,CDF,1,800000', $csv);
        $this->assertTrue(AuditLog::where('action', 'finance.overview_downloaded')->exists());
    }

    #[Test]
    public function it_needs_the_finance_permission_and_a_sensible_period(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/finance/overview')->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/finance/overview?from=2026-12-10&to=2026-12-01')->assertStatus(422);
    }
}
