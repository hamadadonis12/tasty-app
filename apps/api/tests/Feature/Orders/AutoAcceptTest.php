<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Customers\CartValidator;
use App\Application\Customers\OrderPlacement;
use App\Application\Orders\AutoAcceptOrders;
use App\Application\Orders\OrderPayments;
use App\Domain\Orders\OrderPaymentMethod;
use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\BranchClosure;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Restaurant ops, item 3: orders accepted without anyone pressing Accept,
 * per branch, only when the rules allow, once.
 */
final class AutoAcceptTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->buildShop();
        $this->branch->forceFill(['preparation_minutes' => 20])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $settings */
    private function switchOn(array $settings = []): void
    {
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->owner)->putJson("/api/v1/owner/branches/{$this->branch->public_id}/auto-accept", $settings + [
            'enabled' => true, 'channels' => ['delivery', 'pickup'],
        ])->assertOk();
        $this->forgetAuthenticatedUser();
        $this->branch->refresh();
    }

    private function place(string $fulfilment = CartValidator::DELIVERY, OrderPaymentMethod $method = OrderPaymentMethod::Cash): Order
    {
        return app(OrderPlacement::class)->place(
            $this->customer, $this->branch, $fulfilment === CartValidator::PICKUP ? null : $this->address,
            [['item_id' => $this->dish->public_id, 'quantity' => 1]],
            (string) Str::uuid(),
            fulfilment: $fulfilment,
            paymentMethod: $method,
        )->fresh();
    }

    #[Test]
    public function a_new_order_is_accepted_at_once_with_the_branchs_preparation_time(): void
    {
        $this->switchOn();

        $order = $this->place();

        $this->assertSame(OrderStatus::Accepted, $order->status);
        $this->assertNotNull($order->getAttribute('auto_accepted_at'));
        $this->assertSame(20, $order->getAttribute('preparation_minutes'));
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->where('to_status', 'accepted')->where('reason', AutoAcceptOrders::REASON)->where('actor_type', 'system')->count());
    }

    #[Test]
    public function the_preparation_time_set_for_automatic_acceptance_is_used(): void
    {
        $this->switchOn(['preparation_minutes' => 35]);

        $this->assertSame(35, $this->place()->getAttribute('preparation_minutes'));
    }

    #[Test]
    public function switched_off_orders_wait_for_the_kitchen(): void
    {
        $this->assertSame(OrderStatus::Placed, $this->place()->status);
    }

    #[Test]
    public function only_the_channels_chosen_are_accepted(): void
    {
        $this->switchOn(['channels' => ['pickup']]);

        $this->assertSame(OrderStatus::Placed, $this->place()->status);
        $this->assertSame(OrderStatus::Accepted, $this->place(CartValidator::PICKUP)->status);
    }

    #[Test]
    public function an_administrator_override_wins_both_ways_and_the_owners_choice_is_kept(): void
    {
        $admin = User::factory()->admin()->create();
        $this->switchOn();

        $this->actingAs($admin)->putJson("/api/v1/admin/branches/{$this->branch->public_id}/auto-accept", [
            'override' => 'off', 'note' => 'Too many late orders',
        ])->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.owner_choice', true);
        $this->forgetAuthenticatedUser();

        $this->assertSame(OrderStatus::Placed, $this->place()->status);

        // The owner sees who decided it.
        $this->actingAs($this->owner)->getJson("/api/v1/owner/branches/{$this->branch->public_id}/operations")
            ->assertOk()
            ->assertJsonPath('data.auto_accept.enabled', false)
            ->assertJsonPath('data.auto_accept.set_by_tastylife', 'off')
            ->assertJsonPath('data.auto_accept.note', 'Too many late orders');
        $this->forgetAuthenticatedUser();

        // Lifted: the owner's own choice applies again.
        $this->actingAs($admin)->putJson("/api/v1/admin/branches/{$this->branch->public_id}/auto-accept", ['override' => null])
            ->assertOk()->assertJsonPath('data.enabled', true);
        $this->forgetAuthenticatedUser();
        $this->assertSame(OrderStatus::Accepted, $this->place()->status);

        // Forced on although the owner switched it off.
        $this->switchOn(['enabled' => false]);
        $this->actingAs($admin)->putJson("/api/v1/admin/branches/{$this->branch->public_id}/auto-accept", ['override' => 'on'])->assertOk();
        $this->forgetAuthenticatedUser();
        $this->assertSame(OrderStatus::Accepted, $this->place()->status);

        $this->assertSame(3, AuditLog::where('action', 'branch.auto_accept_overridden')->count());
    }

    #[Test]
    public function an_owner_cannot_set_the_override_and_a_stranger_cannot_reach_the_branch(): void
    {
        $this->actingAs($this->owner)->putJson("/api/v1/admin/branches/{$this->branch->public_id}/auto-accept", ['override' => 'on'])
            ->assertStatus(403);
        $this->forgetAuthenticatedUser();

        $stranger = User::factory()->owner()->create();
        $this->actingAs($stranger)->putJson("/api/v1/owner/branches/{$this->branch->public_id}/auto-accept", ['enabled' => true, 'channels' => ['delivery']])
            ->assertNotFound();
    }

    #[Test]
    public function a_paused_branch_does_not_accept_automatically(): void
    {
        $this->switchOn();
        $order = $this->place();
        $order->forceFill(['status' => OrderStatus::Placed, 'auto_accepted_at' => null])->save();

        BranchClosure::factory()->create(['branch_id' => $this->branch->id, 'kind' => 'pause', 'ends_at' => now()->addMinutes(30)]);

        $this->assertFalse(app(AutoAcceptOrders::class)->attempt((int) $order->id));
        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);
    }

    #[Test]
    public function an_order_waiting_for_its_mobile_money_is_accepted_only_once_paid(): void
    {
        $this->switchOn();

        $order = $this->place(method: OrderPaymentMethod::Mpesa);
        $this->assertSame(OrderStatus::Placed, $order->status);
        $this->assertTrue($order->isAwaitingPayment());

        app(OrderPayments::class)->paid($order);

        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    #[Test]
    public function the_sweep_catches_an_order_the_first_try_missed_and_trying_twice_accepts_once(): void
    {
        $order = $this->place();
        $this->assertSame(OrderStatus::Placed, $order->status);

        // Switched on afterwards, as if the queued try never ran.
        $this->switchOn();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:01:00', 'UTC'));

        $this->artisan('restaurants:operations')->assertSuccessful();
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);

        $this->assertFalse(app(AutoAcceptOrders::class)->attempt((int) $order->id));
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->where('to_status', 'accepted')->count());
    }

    #[Test]
    public function an_order_a_member_of_staff_already_accepted_is_left_alone(): void
    {
        $order = $this->place();
        $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'accepted'])->assertOk();
        $this->forgetAuthenticatedUser();
        $this->switchOn();

        $this->assertFalse(app(AutoAcceptOrders::class)->attempt((int) $order->id));
        $this->assertNull($order->fresh()->getAttribute('auto_accepted_at'));
    }

    #[Test]
    public function the_kitchen_screen_can_list_the_orders_accepted_automatically(): void
    {
        $this->switchOn();
        $order = $this->place();

        $this->actingAs($this->owner)->getJson("/api/v1/owner/branches/{$this->branch->public_id}/orders?auto_accepted=1")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $order->public_id)
            ->assertJsonPath('data.0.preparation_minutes', 20)
            ->assertJsonPath('data.0.auto_accepted_at', $order->getAttribute('auto_accepted_at')->toIso8601String());
    }
}
