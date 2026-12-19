<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Growth\PointsExpiry;
use App\Domain\Shared\Currency;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AuditLog;
use App\Models\LoyaltyEntry;
use App\Models\Order;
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

    #[Test]
    public function the_monthly_order_challenge_gives_its_bonus_once_at_each_milestone(): void
    {
        // Off by default: nothing given, nothing shown.
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty')
            ->assertJsonPath('data.challenge.enabled', false)->assertJsonPath('data.challenge.next', null);

        $this->rules(['challenge' => ['enabled' => true, 'milestones' => [['orders' => 3, 'points' => 500], ['orders' => 2, 'points' => 200]]]]);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/loyalty-programme')
            ->assertJsonPath('data.challenge.milestones', [['orders' => 2, 'points' => 200], ['orders' => 3, 'points' => 500]]);

        // Last month's order does not count.
        $this->deliveredOrder(['delivered_at' => now()->subMonth()]);
        $first = $this->deliveredOrder();
        app(LoyaltyLedger::class)->earnForDelivered($first);
        $this->assertFalse(LoyaltyEntry::query()->where('reason', 'bonus')->exists());

        $second = $this->deliveredOrder();
        app(LoyaltyLedger::class)->earnForDelivered($second);
        // A retried completion gives nothing more.
        app(LoyaltyLedger::class)->earnForDelivered($second);
        $bonus = LoyaltyEntry::query()->where('reason', 'bonus')->get();
        $this->assertCount(1, $bonus);
        $this->assertSame(200, (int) $bonus->first()->points);
        $this->assertSame('challenge:2', $bonus->first()->note);

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty')
            ->assertJsonPath('data.challenge.enabled', true)
            ->assertJsonPath('data.challenge.month', '2026-12')
            ->assertJsonPath('data.challenge.delivered', 2)
            ->assertJsonPath('data.challenge.milestones.0.reached', true)
            ->assertJsonPath('data.challenge.next', ['orders' => 3, 'points' => 500, 'orders_left' => 1]);

        // A shorter list replaces the old one.
        $this->rules(['challenge' => ['milestones' => [['orders' => 10, 'points' => 1000]]]]);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/loyalty-programme')
            ->assertJsonPath('data.challenge.milestones', [['orders' => 10, 'points' => 1000]]);
    }

    #[Test]
    public function the_on_time_promise_gives_its_points_once_when_an_order_arrives_late(): void
    {
        $ledger = app(LoyaltyLedger::class);
        $late = fn (): Order => $this->deliveredOrder([
            'promised_arrival_at' => now()->subMinutes(40),
            'delivered_at' => now()->subMinutes(20),
        ]);

        // Off by default: no promise, no credit.
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty')->assertJsonPath('data.on_time.enabled', false);
        $ledger->earnForDelivered($late());
        $this->assertFalse(LoyaltyEntry::query()->where('note', LoyaltyLedger::LATE_NOTE)->exists());

        $this->rules(['on_time' => ['enabled' => true, 'late_minutes' => 15, 'points' => 300]]);
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty')
            ->assertJsonPath('data.on_time', ['enabled' => true, 'late_minutes' => 15, 'points' => 300]);

        // 20 minutes after the promise: late, 300 points, once.
        $order = $late();
        $ledger->earnForDelivered($order);
        $ledger->earnForDelivered($order);
        $credit = LoyaltyEntry::query()->where('note', LoyaltyLedger::LATE_NOTE)->get();
        $this->assertCount(1, $credit);
        $this->assertSame(300, (int) $credit->first()->points);
        $this->assertSame('late_order', $credit->first()->goodwill_reason);
        $this->assertSame(['late_after' => $order->promised_arrival_at->copy()->addMinutes(15)->toIso8601String(), 'points' => 300, 'on_time' => false, 'credited' => true], $ledger->onTimePromise($order->fresh()));

        // 10 minutes after the promise is within the 15: on time, nothing given.
        $onTime = $this->deliveredOrder(['promised_arrival_at' => now()->subMinutes(30), 'delivered_at' => now()->subMinutes(20)]);
        $ledger->earnForDelivered($onTime);
        $this->assertSame(1, LoyaltyEntry::query()->where('note', LoyaltyLedger::LATE_NOTE)->count());
        $this->assertTrue($ledger->onTimePromise($onTime)['on_time']);

        // No promised time (collected, or never estimated): no promise.
        $this->assertNull($ledger->onTimePromise($this->deliveredOrder()));
    }
}
