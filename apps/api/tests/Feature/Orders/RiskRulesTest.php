<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Customers\OrderPlacement;
use App\Application\Devices\DeviceRegistry;
use App\Application\Dispatch\DispatchService;
use App\Application\Orders\OrderStateMachine;
use App\Application\Risk\RiskRules;
use App\Domain\Accounts\Role;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Jobs\DispatchReadyOrder;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\HandoverAttempt;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RiskFlag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Fraud and risk controls (audit G-118).
 */
final class RiskRulesTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $burger;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customer(int $daysOld = 365): Customer
    {
        $login = User::factory()->withRole(Role::Customer)->create();
        $customer = Customer::factory()->create(['user_id' => $login->id]);
        $customer->forceFill(['created_at' => now()->subDays($daysOld)])->save();

        return $customer;
    }

    private function place(Customer $customer, int $quantity = 1): Order
    {
        $address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $customer->id]);

        return app(OrderPlacement::class)->place($customer, $this->branch, $address, [
            ['item_id' => $this->burger->public_id, 'quantity' => $quantity],
        ], (string) Str::uuid());
    }

    #[Test]
    public function a_new_account_placing_a_large_cash_order_is_flagged_and_held_when_holding_is_on(): void
    {
        config(['risk.hold_before_dispatch' => true, 'risk.new_account_cash.order_total_centimes' => 2_000_000]);

        $order = $this->place($this->customer(daysOld: 1), quantity: 3);

        $flag = RiskFlag::query()->sole();
        $this->assertSame('new_account_cash', $flag->rule);
        $this->assertSame($order->id, $flag->order_id);
        $this->assertTrue($order->fresh()?->isOnRiskHold());

        // Ready, but not sent to drivers while held.
        Driver::factory()->readyInGombe()->create();
        $order->forceFill(['status' => OrderStatus::Ready, 'ready_at' => now()])->save();
        (new DispatchReadyOrder($order->id))->handle(app(DispatchService::class));
        $this->assertSame(0, Delivery::query()->count());

        // An administrator releases it; it goes out.
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/orders/{$order->public_id}/release-hold", ['note' => 'Called the customer'])
            ->assertOk()->assertJsonPath('data.on_risk_hold', false);

        $this->assertSame(1, Delivery::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'order.risk_hold_released')->exists());
    }

    #[Test]
    public function without_holding_a_flag_is_raised_but_the_order_is_not_held(): void
    {
        config(['risk.new_account_cash.order_total_centimes' => 100]);

        $order = $this->place($this->customer(daysOld: 1));

        $this->assertSame(1, RiskFlag::query()->count());
        $this->assertFalse($order->fresh()?->isOnRiskHold());
    }

    #[Test]
    public function an_established_account_is_not_flagged(): void
    {
        config(['risk.new_account_cash.order_total_centimes' => 100]);

        $this->place($this->customer(daysOld: 90));

        $this->assertSame(0, RiskFlag::query()->count());
    }

    #[Test]
    public function many_cancellations_raise_one_flag_that_is_refreshed(): void
    {
        config(['risk.cancellations.count' => 2]);
        $customer = $this->customer();

        foreach (range(1, 3) as $n) {
            $order = $this->place($customer);
            app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'changed my mind', CancellationReason::CustomerCancelled);
        }

        $flag = RiskFlag::query()->where('rule', 'cancellations')->sole();
        $this->assertSame(3, $flag->details['cancelled_orders']);
    }

    #[Test]
    public function many_accounts_on_one_phone_are_flagged(): void
    {
        config(['risk.shared_device.accounts' => 3]);

        $customers = [$this->customer(), $this->customer(), $this->customer()];
        // Each signs in on the same phone in turn, the way the app records it.
        foreach ($customers as $customer) {
            app(DeviceRegistry::class)->record(
                User::query()->findOrFail($customer->user_id),
                'customer',
                ['install_id' => 'install-0001', 'platform' => 'android'],
                'fr',
            );
        }

        // The phone's record follows the last account; the history keeps all three.
        $this->assertSame(1, DeviceToken::query()->where('install_id', 'install-0001')->count());

        $this->place($customers[0]);

        $flag = RiskFlag::query()->where('rule', 'shared_device')->sole();
        $this->assertSame('install-0001', $flag->subject_key);
        $this->assertSame(3, $flag->details['accounts_on_device']);
    }

    #[Test]
    public function many_wrong_handover_codes_flag_the_driver(): void
    {
        config(['risk.failed_handover.count' => 3]);
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        foreach (range(1, 2) as $n) {
            HandoverAttempt::create(['delivery_id' => $delivery->id, 'driver_id' => $driver->id, 'result' => 'invalid', 'attempted_at' => now()]);
        }

        app(RiskRules::class)->handoverFailed($driver);
        $this->assertSame(0, RiskFlag::query()->count());

        HandoverAttempt::create(['delivery_id' => $delivery->id, 'driver_id' => $driver->id, 'result' => 'invalid', 'attempted_at' => now()]);
        app(RiskRules::class)->handoverFailed($driver);

        $flag = RiskFlag::query()->sole();
        $this->assertSame('failed_handover', $flag->rule);
        $this->assertSame($driver->id, $flag->driver_id);
    }

    #[Test]
    public function thresholds_are_set_in_the_console_and_clearing_the_last_flag_releases_the_order(): void
    {
        $this->actingAs($this->admin)->putJson('/api/v1/admin/risk/settings', [
            'hold_before_dispatch' => true,
            'new_account_cash' => ['order_total_centimes' => '100'],
        ])->assertOk()->assertJsonPath('data.hold_before_dispatch', true)
            ->assertJsonPath('data.new_account_cash.order_total_centimes', 100)
            // Untouched values keep their defaults.
            ->assertJsonPath('data.cancellations.count', 3);

        $this->assertTrue(AuditLog::query()->where('action', 'settings.risk.changed')->exists());

        $order = $this->place($this->customer(daysOld: 1));
        $this->assertTrue($order->fresh()?->isOnRiskHold());

        $flag = RiskFlag::query()->sole();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/risk/flags?status=open')
            ->assertOk()->assertJsonPath('data.0.id', $flag->public_id)->assertJsonPath('meta.orders_on_hold', 1);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/risk/flags/{$flag->public_id}/resolve", ['decision' => 'cleared', 'note' => 'Regular, new phone'])
            ->assertOk()->assertJsonPath('data.status', 'cleared');

        $this->assertFalse($order->fresh()?->isOnRiskHold());

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->getJson('/api/v1/admin/risk/flags')->assertForbidden();
    }

    #[Test]
    public function a_held_order_cannot_be_dispatched_by_hand_until_released(): void
    {
        config(['risk.hold_before_dispatch' => true, 'risk.new_account_cash.order_total_centimes' => 100]);
        $order = $this->place($this->customer(daysOld: 1));
        $order->forceFill(['status' => OrderStatus::Ready, 'ready_at' => now()])->save();

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")->assertStatus(409);

        try {
            app(RiskRules::class)->release($order->fresh() ?? $order, $this->admin, null);
            app(RiskRules::class)->release($order->fresh() ?? $order, $this->admin, null);
            $this->fail('Releasing twice should be refused.');
        } catch (DomainException) {
            $this->assertFalse($order->fresh()?->isOnRiskHold());
        }
    }
}
