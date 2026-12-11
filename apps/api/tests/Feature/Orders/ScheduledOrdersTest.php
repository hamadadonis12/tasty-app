<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Customers\QuoteBook;
use App\Application\Orders\OrderScheduling;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Accounts\Role;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Orders for later (tracker G-124).
 *
 * The customer picks a slot from the branch's hours, at least preparation and
 * travel ahead. The order waits as "scheduled" - priced, stock taken, not the
 * restaurant's yet - and the scheduler releases it at the slot minus
 * preparation and travel time, after checking the branch is still trading.
 * Until then the customer can cancel it at no cost.
 *
 * The clock: 10:00 in Kinshasa (09:00 UTC) on a Thursday. The branch is open
 * 08:00-22:00 every day, prepares in 20 minutes, and the address is next door,
 * so the travel estimate is the 10-minute dispatch buffer alone: 30 minutes'
 * notice, the first slot at 10:30.
 */
final class ScheduledOrdersTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private CustomerAddress $address;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe', 'preparation_minutes' => 20]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);

        $login = User::factory()->withRole(Role::Customer)->create();
        $this->customer = Customer::factory()->create(['phone' => '+243850000001', 'user_id' => $login->id]);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customerUser(): User
    {
        return User::query()->findOrFail($this->customer->user_id);
    }

    /** @param  array<string, mixed>  $extra */
    private function place(array $extra = []): TestResponse
    {
        $this->forgetAuthenticatedUser();
        $quote = $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
        ] + array_intersect_key($extra, array_flip(['scheduled_for'])))->assertOk()->json('data');

        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
                'quote_id' => $quote['quote']['id'] ?? null,
                'client_total_centimes' => $quote['total_centimes'],
            ] + $extra);
    }

    private function slotsResponse(): array
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())
            ->getJson("/api/v1/customer/branches/{$this->branch->public_id}/slots?address_id={$this->address->public_id}")
            ->assertOk()->json('data');
    }

    private function ownerList(string $query): array
    {
        $this->forgetAuthenticatedUser();

        return (array) $this->actingAs($this->owner)
            ->getJson("/api/v1/owner/branches/{$this->branch->public_id}/orders?{$query}")
            ->assertOk()->json('data.*.id');
    }

    private function release(): void
    {
        $this->artisan('orders:release-scheduled')->assertSuccessful();
    }

    // --- Slots ----------------------------------------------------------------

    #[Test]
    public function slots_start_after_preparation_and_travel_and_follow_the_opening_hours(): void
    {
        $data = $this->slotsResponse();

        $this->assertTrue($data['enabled']);
        $this->assertSame(15, $data['slot_minutes']);
        $this->assertSame(30, $data['lead_minutes']);

        $today = $data['days'][0];
        $this->assertSame('2026-12-03', $today['date']);
        // 10:00 now + 30 minutes' notice.
        $this->assertSame('10:30', $today['slots'][0]['local_time']);
        $this->assertSame('2026-12-03T09:30:00+00:00', $today['slots'][0]['starts_at']);
        // The kitchen must get it by 21:40 to finish before closing at
        // 22:00; ten minutes on the road makes 22:00 the last slot.
        $this->assertSame('22:00', end($today['slots'])['local_time']);

        // Today and three more days, from opening plus notice.
        $this->assertCount(4, $data['days']);
        $this->assertSame('08:30', $data['days'][1]['slots'][0]['local_time']);
    }

    #[Test]
    public function busy_mode_and_closures_move_the_slots(): void
    {
        $this->branch->forceFill(['busy_extra_minutes' => 30, 'busy_until' => now()->addHours(2)])->save();
        BranchClosure::query()->create([
            'branch_id' => $this->branch->id,
            'starts_at' => Carbon::parse('2026-12-03 12:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2026-12-03 15:00:00', 'UTC'),
            'reason' => 'Power cut',
        ]);

        $slots = array_column($this->slotsResponse()['days'][0]['slots'], 'local_time');

        // 20 + 30 busy minutes + 10 travel: the first slot is 11:00.
        $this->assertSame('11:00', $slots[0]);
        // Closed 13:00-16:00 local: nothing the kitchen would get inside it.
        $this->assertNotContains('14:00', $slots);
        $this->assertContains('17:00', $slots);
    }

    // --- Placing ------------------------------------------------------------

    #[Test]
    public function an_order_for_later_waits_as_scheduled_and_the_restaurant_sees_it_only_as_upcoming(): void
    {
        $response = $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated()
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.is_scheduled', true)
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.can_cancel', true)
            ->assertJsonPath('data.scheduled_for', '2026-12-03T17:00:00+00:00');

        $order = Order::query()->sole();
        $this->assertSame(OrderStatus::Scheduled, $order->status);
        $this->assertSame(10, $order->scheduled_travel_minutes);
        $this->assertSame('scheduled', OrderEvent::query()->sole()->to_status);

        // Not live for the kitchen; listed with the upcoming orders.
        $this->assertNotContains($order->public_id, $this->ownerList('live=1'));
        $this->assertContains($order->public_id, $this->ownerList('scheduled=1'));

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->owner)->getJson("/api/v1/owner/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.scheduled_for', '2026-12-03T17:00:00+00:00')
            // 18:00 local, minus 20 minutes of cooking and 10 of travel.
            ->assertJsonPath('data.releases_at', '2026-12-03T16:30:00+00:00')
            ->assertJsonPath('data.available_stages', ['cancelled']);

        // It is not "on the way": the customer can still order now.
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/orders/active')->assertOk()->assertJsonPath('data', null);
        $this->place()->assertCreated()->assertJsonPath('data.status', 'placed');
        $this->assertNotNull($response->json('data.id'));
    }

    #[Test]
    public function a_slot_that_cannot_be_met_is_refused_and_nothing_is_written(): void
    {
        // Too soon: 10:15 local is inside the 30 minutes' notice.
        $this->place(['scheduled_for' => '2026-12-03T09:15:00+00:00'])->assertStatus(409)
            ->assertJsonPath('error.code', 'SLOT_UNAVAILABLE')
            ->assertJsonPath('error.details.reason', 'too_soon');
        // Outside the hours: 23:00 local.
        $this->place(['scheduled_for' => '2026-12-03T22:00:00+00:00'])->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'branch_closed');
        // Too far ahead.
        $this->place(['scheduled_for' => '2026-12-10T12:00:00+00:00'])->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'too_far');
        // Not on the 15-minute grid.
        $this->place(['scheduled_for' => '2026-12-03T17:07:00+00:00'])->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'not_a_slot');

        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function the_cart_says_whether_a_slot_can_be_booked(): void
    {
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
            'scheduled_for' => '2026-12-03T22:00:00+00:00',
        ])->assertOk()
            ->assertJsonPath('data.schedule.bookable', false)
            ->assertJsonPath('data.schedule.reason', 'branch_closed');
    }

    #[Test]
    public function a_branch_closed_now_still_takes_orders_for_when_it_is_open(): void
    {
        // 06:00 local: closed until 08:00.
        Carbon::setTestNow(Carbon::parse('2026-12-03 05:00:00', 'UTC'));

        $this->place()->assertStatus(409)->assertJsonPath('error.code', 'BRANCH_CLOSED');
        $this->place(['scheduled_for' => '2026-12-03T08:00:00+00:00'])->assertCreated()
            ->assertJsonPath('data.status', 'scheduled');
    }

    #[Test]
    public function a_customer_may_have_only_a_few_orders_waiting(): void
    {
        config(['orders.scheduling.max_waiting_per_customer' => 1]);

        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();
        $this->place(['scheduled_for' => '2026-12-03T18:00:00+00:00'])->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'too_many_waiting');
    }

    #[Test]
    public function scheduling_can_be_switched_off(): void
    {
        config(['orders.scheduling.enabled' => false]);

        $this->assertFalse($this->slotsResponse()['enabled']);
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'scheduling_off');
    }

    // --- Release ------------------------------------------------------------

    #[Test]
    public function the_scheduler_releases_the_order_at_slot_minus_preparation_and_travel(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();
        $order = Order::query()->sole();

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:29:00', 'UTC'));
        $this->release();
        $this->assertSame(OrderStatus::Scheduled, $order->fresh()->status);

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:30:00', 'UTC'));
        $this->release();

        $order = $order->fresh();
        $this->assertSame(OrderStatus::Placed, $order->status);
        $this->assertTrue($order->released_at->equalTo(now()));
        $this->assertContains($order->public_id, $this->ownerList('live=1'));
        $this->assertTrue(OrderEvent::query()->where('from_status', 'scheduled')->where('to_status', 'placed')->exists());

        // The time to accept counts from the release, not from placing.
        Carbon::setTestNow(Carbon::parse('2026-12-03 16:40:00', 'UTC'));
        $this->artisan('orders:cancel-unaccepted')->assertSuccessful();
        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);
    }

    #[Test]
    public function busy_mode_at_release_time_releases_earlier(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:05:00', 'UTC'));
        $this->branch->forceFill(['busy_extra_minutes' => 30, 'busy_until' => now()->addHour()])->save();
        $this->release();

        $this->assertSame(OrderStatus::Placed, Order::query()->sole()->status);
    }

    #[Test]
    public function a_branch_closed_at_release_time_cancels_the_order_with_its_reason(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();
        BranchClosure::query()->create(['branch_id' => $this->branch->id, 'starts_at' => Carbon::parse('2026-12-03 15:00:00', 'UTC'), 'ends_at' => null, 'reason' => 'Flooded']);

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:30:00', 'UTC'));
        $this->release();

        $order = Order::query()->sole();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame('schedule_missed', $order->cancellation_code);
    }

    #[Test]
    public function an_order_the_scheduler_missed_by_far_is_cancelled_not_cooked(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-12-03 18:30:00', 'UTC'));
        $this->release();

        $this->assertSame('schedule_missed', Order::query()->sole()->cancellation_code);
    }

    #[Test]
    public function an_order_for_later_waiting_for_its_payment_is_not_released_and_expires_as_usual(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T10:00:00+00:00', 'payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();
        $this->assertTrue($order->isAwaitingPayment());

        Carbon::setTestNow(Carbon::parse('2026-12-03 09:30:00', 'UTC'));
        $this->release();
        $this->assertSame(OrderStatus::Scheduled, $order->fresh()->status);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame('payment_not_received', $order->fresh()->cancellation_code);
    }

    // --- Cancelling ---------------------------------------------------------

    #[Test]
    public function the_customer_cancels_free_until_release_and_the_stock_comes_back(): void
    {
        BranchMenuItem::query()->create(['branch_id' => $this->branch->id, 'menu_item_id' => $this->burger->id, 'availability' => 'available', 'stock_count' => 5]);

        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();
        $order = Order::query()->sole();
        $this->assertSame(4, BranchMenuItem::query()->sole()->stock_count);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_code', 'customer_cancelled');

        $this->assertSame(5, BranchMenuItem::query()->sole()->stock_count);
    }

    #[Test]
    public function a_paid_order_for_later_cancelled_by_the_customer_is_refunded(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00', 'payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();
        $order->forceFill(['paid_at' => now()])->save();
        Payment::query()->create([
            'order_id' => $order->id, 'customer_id' => $this->customer->id, 'provider' => 'simulated', 'method' => 'orange_money',
            'payer_last4' => '1234', 'amount_centimes' => $order->total_centimes, 'currency' => 'CDF', 'status' => 'succeeded',
        ]);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/cancel")->assertOk();

        $this->assertNotNull(Payment::query()->sole()->refund_required_at);
    }

    #[Test]
    public function the_release_rule_uses_the_travel_estimate_taken_at_placement(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();
        $order = Order::query()->with('branch')->sole();

        $this->assertSame('2026-12-03T16:30:00+00:00', app(OrderScheduling::class)->releaseAt($order)?->toIso8601String());
        $this->assertInstanceOf(CarbonImmutable::class, app(OrderScheduling::class)->releaseAt($order));
    }

    // --- Review fixes (PR #52 review A2, A5, A6, A10) --------------------------

    #[Test]
    public function a_slot_takes_only_so_many_orders_and_a_full_slot_is_not_offered(): void
    {
        config(['orders.scheduling.max_per_slot' => 1]);

        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();
        $this->assertNotContains('2026-12-03T17:00:00+00:00', array_column($this->slotsResponse()['days'][0]['slots'], 'starts_at'));

        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertStatus(409)
            ->assertJsonPath('error.code', 'SLOT_UNAVAILABLE')
            ->assertJsonPath('error.details.reason', 'full');
        $this->assertSame(1, Order::query()->count());

        // A cancelled order frees its place.
        Order::query()->sole()->forceFill(['status' => OrderStatus::Cancelled])->save();
        $this->assertContains('2026-12-03T17:00:00+00:00', array_column($this->slotsResponse()['days'][0]['slots'], 'starts_at'));
    }

    #[Test]
    public function a_released_order_is_not_flagged_as_waiting_since_it_was_booked(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:30:00', 'UTC'));
        $this->release();

        $this->forgetAuthenticatedUser();
        $alerts = (array) $this->actingAs($this->owner)
            ->getJson("/api/v1/owner/branches/{$this->branch->public_id}/dashboard")
            ->assertOk()->json('data.alerts');
        $this->assertNotContains('unaccepted_orders', array_column($alerts, 'type'));
    }

    #[Test]
    public function a_released_order_and_one_already_on_its_way_are_both_named(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();
        $later = Order::query()->sole();

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:20:00', 'UTC'));
        $now = $this->place()->assertCreated()->json('data.id');

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:30:00', 'UTC'));
        $this->release();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/orders/active')->assertOk()
            // The one that most recently went to its kitchen, and the other.
            ->assertJsonPath('data.id', $later->public_id)
            ->assertJsonPath('meta.also_active.0.id', $now);
    }

    #[Test]
    public function a_new_price_for_an_order_for_later_is_for_the_slot_not_for_now(): void
    {
        // 06:00 local, closed until 08:00: priced "now", nothing could be quoted.
        Carbon::setTestNow(Carbon::parse('2026-12-03 05:00:00', 'UTC'));
        $this->forgetAuthenticatedUser();
        $quote = $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
            'scheduled_for' => '2026-12-03T09:00:00+00:00',
        ])->assertOk()->json('data');

        Carbon::setTestNow(now()->addMinutes(QuoteBook::lockMinutes() + 1));
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $quote['total_centimes'],
                'scheduled_for' => '2026-12-03T09:00:00+00:00',
            ])->assertStatus(409)
            ->assertJsonPath('error.code', 'QUOTE_EXPIRED')
            ->assertJsonStructure(['error' => ['details' => ['quote' => ['id', 'total_centimes']]]]);
    }

    // --- With the locked-row guards (PR #52 review B3, B4) ------------------

    #[Test]
    public function once_released_and_accepted_an_order_for_later_is_no_longer_the_customers_to_cancel(): void
    {
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00'])->assertCreated();
        $order = Order::query()->sole();

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:30:00', 'UTC'));
        $this->release();
        app(OrderStateMachine::class)->transition($order->fresh(), OrderStatus::Accepted, $this->owner);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/cancel")->assertStatus(409)
            ->assertJsonPath('error.details.hint', 'restaurant_already_accepted');
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    #[Test]
    public function a_paid_order_for_later_has_its_full_time_to_be_accepted_after_release(): void
    {
        // Paid by mobile money hours before its slot.
        $this->place(['scheduled_for' => '2026-12-03T17:00:00+00:00', 'payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();
        $order->forceFill(['paid_at' => now()])->save();

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:30:00', 'UTC'));
        $this->release();
        Carbon::setTestNow(Carbon::parse('2026-12-03 16:31:00', 'UTC'));
        $this->artisan('orders:cancel-unaccepted')->assertSuccessful();

        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);

        Carbon::setTestNow(Carbon::parse('2026-12-03 16:30:00', 'UTC')->addMinutes((int) config('orders.accept_within_minutes') + 1));
        $this->artisan('orders:cancel-unaccepted')->assertSuccessful();
        $this->assertSame('not_accepted', $order->fresh()->cancellation_code);
    }
}
