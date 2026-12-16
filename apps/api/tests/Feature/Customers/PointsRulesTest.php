<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Growth\PointsExpiry;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AuditLog;
use App\Models\LoyaltyEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The points rules administrators set (TastyLife Plus package): earning
 * rate, point value, limits, the on/off switch, expiry and what points
 * buy - each change audited and read by checkout, delivery and the app.
 */
final class PointsRulesTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $changes */
    private function rules(array $changes): void
    {
        $this->actingAs($this->admin)->patchJson('/api/v1/admin/loyalty-programme', $changes)->assertOk();
    }

    #[Test]
    public function the_defaults_are_what_the_app_did_before(): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/admin/loyalty-programme')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.points_per_1000_fc', 10)
            ->assertJsonPath('data.point_value_centimes', 100)
            ->assertJsonPath('data.expiry_months', 0);

        // 10 000 FC of food: 100 points, as before the rules existed.
        $this->assertSame(100, app(LoyaltyLedger::class)->earnForDelivered($this->deliveredOrder())?->points);
    }

    #[Test]
    public function an_administrator_changes_the_rates_and_the_change_is_audited_and_used(): void
    {
        $this->rules(['points_per_1000_fc' => 25, 'point_value_centimes' => 200, 'redeem' => ['quick_points' => [100, 300]]]);

        $this->assertTrue(AuditLog::query()->where('action', 'settings.loyalty.changed')->exists());
        $this->assertSame(250, app(LoyaltyLedger::class)->earnForDelivered($this->deliveredOrder())?->points);

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty')
            ->assertOk()
            ->assertJsonPath('data.points', 250)
            ->assertJsonPath('data.value_centimes', 50000)
            ->assertJsonPath('data.programme.points_per_1000_fc', 25)
            ->assertJsonPath('data.programme.redeem_options.0.points', 100)
            ->assertJsonPath('data.programme.redeem_options.0.value_centimes', 20000)
            ->assertJsonCount(2, 'data.programme.redeem_options');

        // A shorter list replaces the longer one, never merged into it.
        $this->rules(['redeem' => ['quick_points' => [50]]]);
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty')->assertJsonCount(1, 'data.programme.redeem_options');
    }

    #[Test]
    public function the_limits_cap_spending_and_earning(): void
    {
        $this->rules(['caps' => ['max_points_per_order' => 300, 'max_share_of_food_percent' => 50, 'max_earned_per_order' => 40]]);
        $ledger = app(LoyaltyLedger::class);

        // At most 300 points an order.
        $this->assertSame(['points' => 300, 'discount_minor' => 30000], $ledger->discountFor(5000, 10000000, Currency::CDF));
        // At most half of 400 FC of food.
        $this->assertSame(['points' => 200, 'discount_minor' => 20000], $ledger->discountFor(300, 40000, Currency::CDF));
        $this->assertSame(40, $ledger->earnForDelivered($this->deliveredOrder())?->points);
    }

    #[Test]
    public function switched_off_points_are_neither_earned_nor_spent(): void
    {
        LoyaltyEntry::create(['customer_id' => $this->customer->id, 'reason' => 'bonus', 'points' => 500, 'occurred_at' => now()]);
        $this->rules(['enabled' => false]);

        $this->assertNull(app(LoyaltyLedger::class)->earnForDelivered($this->deliveredOrder()));

        $this->expectException(DomainException::class);
        app(LoyaltyLedger::class)->redeem($this->customer, 100);
    }

    #[Test]
    public function points_expire_oldest_first_and_the_app_is_warned_before(): void
    {
        $this->rules(['expiry_months' => 12, 'expiry_warning_days' => 30]);
        LoyaltyEntry::create(['customer_id' => $this->customer->id, 'reason' => 'earned', 'points' => 300, 'occurred_at' => now()->subMonths(12)->addDays(10)]);
        LoyaltyEntry::create(['customer_id' => $this->customer->id, 'reason' => 'earned', 'points' => 200, 'occurred_at' => now()->subMonths(2)]);
        // A spend takes from the oldest points.
        LoyaltyEntry::create(['customer_id' => $this->customer->id, 'reason' => 'redeemed', 'points' => -100, 'occurred_at' => now()->subMonth()]);

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty')
            ->assertOk()
            ->assertJsonPath('data.expiring_soon.points', 200)
            ->assertJsonPath('data.expiring_soon.first_on', '2026-12-13T10:00:00+00:00');

        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'UTC'));
        $this->assertSame(200, app(PointsExpiry::class)->expireDue());
        $this->assertSame(200, app(LoyaltyLedger::class)->balanceFor($this->customer));
        // Run again: nothing more is due.
        $this->assertSame(0, app(PointsExpiry::class)->expireDue());
        $this->assertSame('expired', LoyaltyEntry::query()->latest('id')->value('reason'));
    }

    #[Test]
    public function bad_rules_are_refused(): void
    {
        $this->actingAs($this->admin)->patchJson('/api/v1/admin/loyalty-programme', ['plus_multiplier_percent' => 50])->assertUnprocessable();
        $this->actingAs($this->admin)->patchJson('/api/v1/admin/loyalty-programme', ['caps' => ['max_share_of_food_percent' => 0]])->assertUnprocessable();
    }
}
