<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Accounts\Role;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Http\Api\V1\Resources\CustomerOrderResource;
use App\Jobs\DispatchReadyOrder;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\DeliveryFailure;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Pickup, busy mode, failed deliveries and adjustments (audit G-131).
 */
final class OperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private Branch $gombe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        Storage::fake('documents');

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->gombe = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe', 'preparation_minutes' => 20]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->gombe->id]);
        }

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id]);
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A customer who can sign in, so inbox messages have someone to reach. */
    private function customerId(): int
    {
        $login = User::factory()->withRole(Role::Customer)->create();

        return Customer::factory()->create(['user_id' => $login->id])->id;
    }

    private function as(User $user): self
    {
        $this->forgetAuthenticatedUser();
        $this->actingAs($user);

        return $this;
    }

    private function stage(Order $order, string $to): TestResponse
    {
        return $this->as($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => $to]);
    }

    // --- Pickup ---------------------------------------------------------------

    #[Test]
    public function a_pickup_order_is_collected_at_the_counter_and_never_sent_to_drivers(): void
    {
        $order = Order::factory()->create([
            'branch_id' => $this->gombe->id,
            'fulfilment' => 'pickup',
            'delivery_fee_centimes' => 0,
            'total_centimes' => 850000,
            'customer_address_id' => null,
        ]);

        $this->stage($order, 'accepted')->assertOk();
        $this->stage($order, 'preparing')->assertOk();
        $this->stage($order, 'ready')->assertOk()
            ->assertJsonPath('data.fulfilment', 'pickup')
            ->assertJsonPath('data.available_stages', ['delivered', 'cancelled']);

        // Even if something queues dispatch for it, no delivery is created.
        (new DispatchReadyOrder($order->id))->handle(app(DispatchService::class));
        $this->assertSame(0, Delivery::query()->count());

        $this->stage($order, 'delivered')->assertOk()->assertJsonPath('data.status', 'delivered');

        // And a delivery order cannot be "collected" by the kitchen.
        $delivery = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $this->stage($delivery, 'delivered')->assertStatus(409);
    }

    // --- Busy mode ------------------------------------------------------------

    #[Test]
    public function busy_mode_adds_minutes_for_a_while_and_ends_by_itself(): void
    {
        $this->as($this->owner)->putJson("/api/v1/owner/branches/{$this->gombe->public_id}/busy", [
            'extra_minutes' => 20,
            'for_minutes' => 60,
        ])->assertOk()->assertJsonPath('data.busy.extra_minutes', 20)
            ->assertJsonPath('data.effective_preparation_minutes', 40);

        $this->as($this->owner)->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/hours")
            ->assertOk()->assertJsonPath('data.busy.extra_minutes', 20);

        // Customers see the longer wait on the menu.
        $this->forgetAuthenticatedUser();
        $this->getJson("/api/v1/customer/branches/{$this->gombe->public_id}/menu?lat=-4.3167&lng=15.3")
            ->assertOk()->assertJsonPath('data.branch.preparation_minutes', 40)->assertJsonPath('data.branch.busy', true);

        Carbon::setTestNow(now()->addMinutes(61));
        $this->assertFalse($this->gombe->fresh()?->isBusy());
        $this->assertSame(20, $this->gombe->fresh()?->effectivePreparationMinutes());

        // Switched off by hand, too.
        $this->as($this->owner)->putJson("/api/v1/owner/branches/{$this->gombe->public_id}/busy", ['extra_minutes' => 15, 'for_minutes' => 30])->assertOk();
        $this->as($this->owner)->deleteJson("/api/v1/owner/branches/{$this->gombe->public_id}/busy")->assertOk()->assertJsonPath('data.busy', null);
    }

    #[Test]
    public function busy_mode_has_limits(): void
    {
        $this->as($this->owner)->putJson("/api/v1/owner/branches/{$this->gombe->public_id}/busy", ['extra_minutes' => 500, 'for_minutes' => 60])
            ->assertStatus(422);
    }

    // --- Adjustments ------------------------------------------------------------

    private function orderWithTwoLines(): Order
    {
        $order = Order::factory()->status(OrderStatus::Preparing)->create([
            'branch_id' => $this->gombe->id,
            'customer_id' => $this->customerId(),
            'subtotal_centimes' => 2550000,
            'delivery_fee_centimes' => 250000,
            'total_centimes' => 2800000,
        ]);

        OrderItem::create(['order_id' => $order->id, 'name' => 'Lab Classic', 'unit_price_centimes' => 850000, 'quantity' => 2, 'line_total_centimes' => 1700000]);
        OrderItem::create(['order_id' => $order->id, 'name' => 'Fries', 'unit_price_centimes' => 850000, 'quantity' => 1, 'line_total_centimes' => 850000]);

        return $order;
    }

    #[Test]
    public function an_item_that_ran_out_comes_off_the_order_with_a_record_and_the_customer_is_told(): void
    {
        $order = $this->orderWithTwoLines();
        $classic = OrderItem::query()->where('name', 'Lab Classic')->sole();

        $this->as($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/adjustments", [
                'order_item_id' => $classic->public_id,
                'quantity' => 1,
                'reason' => 'item_unavailable',
            ])->assertCreated()
            ->assertJsonPath('data.subtotal_centimes', 1700000)
            ->assertJsonPath('data.total_centimes', 1950000)
            ->assertJsonPath('data.adjustments.0.item', 'Lab Classic')
            ->assertJsonPath('data.adjustments.0.refund_status', 'none');

        $this->assertSame(1, $classic->fresh()?->quantity);
        $this->assertSame(850000, (int) $order->fresh()?->getAttribute('adjusted_centimes'));

        $note = DB::table('user_notifications')->where('type', 'order.adjusted')->sole();
        $this->assertSame($order->customer?->user_id, $note->user_id);
    }

    #[Test]
    public function the_busy_time_fee_stays_on_the_order_when_an_item_comes_off(): void
    {
        $order = $this->orderWithTwoLines();
        $order->forceFill(['busy_fee_centimes' => 100000, 'total_centimes' => 2900000])->save();
        $classic = OrderItem::query()->where('order_id', $order->id)->where('name', 'Lab Classic')->sole();

        // One Lab Classic (8,500 FC) off: food 17,000 + delivery 2,500 +
        // busy fee 1,000 = 20,500 FC. Only the item is taken off the total.
        $this->as($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/adjustments", [
                'order_item_id' => $classic->public_id, 'quantity' => 1, 'reason' => 'item_unavailable',
            ])->assertCreated()
            ->assertJsonPath('data.subtotal_centimes', 1700000)
            ->assertJsonPath('data.total_centimes', 2050000);

        $this->assertSame(850000, (int) $order->fresh()?->getAttribute('adjusted_centimes'));
    }

    /**
     * Subtotal 25,500 FC, of which points paid 18,000 FC (18,000 points) and a
     * code 2,000 FC.
     */
    private function orderPaidMostlyWithPoints(): Order
    {
        $order = $this->orderWithTwoLines();
        $order->forceFill([
            'discount_centimes' => 2000000, 'code_discount_centimes' => 200000, 'loyalty_points_redeemed' => 18000,
            'total_centimes' => 2800000 - 2000000,
        ])->save();
        LoyaltyEntry::factory()->create(['customer_id' => $order->customer_id, 'reason' => 'redeemed', 'points' => -18000, 'order_id' => $order->id]);

        return $order;
    }

    private function takeOffClassic(Order $order, int $quantity): void
    {
        $classic = OrderItem::query()->where('order_id', $order->id)->where('name', 'Lab Classic')->sole();
        $this->as($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/adjustments", [
                'order_item_id' => $classic->public_id, 'quantity' => $quantity, 'reason' => 'item_unavailable',
            ])->assertCreated();
    }

    #[Test]
    public function review_f6_points_the_smaller_order_no_longer_uses_are_given_back(): void
    {
        $order = $this->orderPaidMostlyWithPoints();

        // Two Lab Classics (17,000 FC) off: the food left is 8,500 FC, so
        // only 8,500 FC of the 20,000 FC discount still fits. The 11,500 FC
        // that no longer fits comes off the points first: 11,500 points back.
        $this->takeOffClassic($order, 2);

        $order = $order->fresh();
        $this->assertSame(850000, (int) $order->discount_centimes);
        $this->assertSame(200000, (int) $order->getAttribute('code_discount_centimes'));
        $this->assertSame(6500, (int) $order->getAttribute('loyalty_points_redeemed'));

        $back = LoyaltyEntry::where('order_id', $order->id)->where('reason', 'reversed')->sole();
        $this->assertSame(11500, (int) $back->points);
        $this->assertSame(-6500, (int) LoyaltyEntry::where('order_id', $order->id)->sum('points'));

        $audit = AuditLog::where('action', 'order.adjusted')->sole();
        $this->assertSame(11500, $audit->after['loyalty_points_returned']);

        // The customer's ledger says an item came off, not that the order
        // was cancelled (PR #50 review).
        $customerUser = User::query()->findOrFail($order->customer?->user_id);
        $this->actingAs($customerUser)->getJson('/api/v1/customer/loyalty/ledger', ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonFragment(['note' => "Returned from order {$order->reference}: an item was taken off"]);
    }

    #[Test]
    public function nf155_points_come_back_in_proportion_to_those_spent_not_at_todays_value(): void
    {
        // 9,000 points paid for 18,000 FC of food: they were worth 2 FC each
        // then (on a dollar order, the rate has moved since).
        $order = $this->orderPaidMostlyWithPoints();
        $order->forceFill(['loyalty_points_redeemed' => 9000])->save();
        LoyaltyEntry::where('order_id', $order->id)->update(['points' => -9000]);

        // 11,500 FC of the 18,000 FC paid in points no longer fits.
        $this->takeOffClassic($order, 2);

        $back = LoyaltyEntry::where('order_id', $order->id)->where('reason', 'reversed')->sole();
        $this->assertSame(5750, (int) $back->points);
        $this->assertSame(3250, (int) $order->fresh()->getAttribute('loyalty_points_redeemed'));
        $this->assertSame(200000, (int) $order->fresh()->getAttribute('code_discount_centimes'));
    }

    #[Test]
    public function review_f6_cancelling_afterwards_returns_only_the_points_still_spent(): void
    {
        $order = $this->orderPaidMostlyWithPoints();
        $this->takeOffClassic($order, 2);

        app(OrderStateMachine::class)->transition($order->fresh(), OrderStatus::Cancelled, null, 'test');

        // 11,500 back on the take-off, 6,500 on the cancellation: 18,000, never more.
        $this->assertSame(0, (int) LoyaltyEntry::where('order_id', $order->id)->sum('points'));
        $this->assertSame([11500, 6500], LoyaltyEntry::where('order_id', $order->id)->where('reason', 'reversed')->orderBy('id')->pluck('points')->map(fn ($p) => (int) $p)->all());
    }

    #[Test]
    public function a_paid_order_records_a_refund_due_and_the_whole_order_cannot_be_emptied(): void
    {
        $order = $this->orderWithTwoLines();
        DB::table('payments')->insert([
            'public_id' => (string) Str::uuid(), 'order_id' => $order->id, 'customer_id' => $order->customer_id,
            'provider' => 'simulated', 'method' => 'mpesa', 'payer_last4' => '0001', 'status' => 'succeeded',
            'amount_centimes' => 2800000, 'currency' => 'CDF', 'succeeded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $fries = OrderItem::query()->where('name', 'Fries')->sole();

        $this->as($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/adjustments", [
                'order_item_id' => $fries->public_id, 'quantity' => 1, 'reason' => 'item_unavailable',
            ])->assertCreated();

        $adjustment = OrderAdjustment::query()->sole();
        $this->assertSame('due', $adjustment->refund_status);
        $this->assertSame(850000, $adjustment->refund_centimes);
        $this->assertNull(OrderItem::query()->where('name', 'Fries')->first());

        $classic = OrderItem::query()->where('name', 'Lab Classic')->sole();
        $this->as($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/adjustments", [
                'order_item_id' => $classic->public_id, 'quantity' => 2, 'reason' => 'item_unavailable',
            ])->assertStatus(422);
    }

    #[Test]
    public function nothing_comes_off_once_the_driver_has_the_food(): void
    {
        $order = $this->orderWithTwoLines();
        $order->forceFill(['status' => OrderStatus::PickedUp])->save();
        $item = OrderItem::query()->firstOrFail();

        $this->as($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/adjustments", [
                'order_item_id' => $item->public_id, 'quantity' => 1, 'reason' => 'item_unavailable',
            ])->assertStatus(409);
    }

    // --- Failed deliveries ---------------------------------------------------------

    /** A delivery whose driver is standing at the customer's door. */
    private function arrivedDelivery(): array
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id, 'customer_id' => $this->customerId()]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->where('driver_id', $driver->id)->sole(), $driver);

        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp, DeliveryStage::ToCustomer, DeliveryStage::Arrived] as $stage) {
            $delivery = app(DeliveryStateMachine::class)->advance($delivery, $stage, $driver);
        }

        return [$driver, $delivery, $order];
    }

    private function report(Driver $driver, Delivery $delivery, array $fields): TestResponse
    {
        return $this->as($driver->user)->post("/api/v1/driver/delivery/{$delivery->public_id}/failed", $fields, ['Accept' => 'application/json']);
    }

    #[Test]
    public function a_driver_reports_a_failed_delivery_after_waiting_and_operations_close_it(): void
    {
        [$driver, $delivery, $order] = $this->arrivedDelivery();

        // Too early, and a photo is needed.
        $this->report($driver, $delivery, ['reason' => 'customer_unreachable'])->assertStatus(422);
        $this->report($driver, $delivery, ['reason' => 'customer_unreachable', 'photo' => UploadedFile::fake()->image('door.jpg')])
            ->assertStatus(409)->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');

        Carbon::setTestNow(now()->addMinutes((int) config('orders.failed_delivery_wait_minutes') + 1));

        $this->report($driver, $delivery, [
            'reason' => 'customer_unreachable',
            'note' => 'Called three times',
            'photo' => UploadedFile::fake()->image('door.jpg'),
        ])->assertCreated()->assertJsonPath('data.food_instruction', 'return');

        // The driver is free and paid for the trip.
        $this->assertSame(DeliveryStage::Cancelled, $delivery->fresh()?->stage);
        $this->assertNotNull($driver->fresh()?->idle_since);
        $this->assertTrue(DriverEarning::query()->where('delivery_id', $delivery->id)->exists());

        // The customer is told at once, in the app and on the order.
        $this->assertTrue(DB::table('user_notifications')->where('type', 'order.delivery_failed')->exists());
        $this->assertNotNull($order->fresh()?->getAttribute('delivery_failed_at'));

        $failure = DeliveryFailure::query()->sole();
        $this->assertNotNull($failure->evidence_path);
        Storage::disk('documents')->assertExists((string) $failure->evidence_path);

        // Operations see it, open the photo and close it.
        $this->as($this->admin)->getJson('/api/v1/admin/delivery-failures?status=open')
            ->assertOk()->assertJsonPath('data.0.reason', 'customer_unreachable')->assertJsonPath('data.0.has_photo', true);
        $this->as($this->admin)->get("/api/v1/admin/delivery-failures/{$failure->public_id}/evidence")
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $this->as($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/delivery-failures/{$failure->public_id}/resolve", ['outcome' => 'returned'])
            ->assertOk()->assertJsonPath('data.status', 'returned');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()?->status);
        $this->assertSame(CancellationReason::DeliveryFailed->value, $order->fresh()?->cancellation_code);

        // The photo goes after the retention period; the report stays (G-45).
        $path = (string) $failure->evidence_path;
        $this->artisan('deliveries:prune-proof-photos')->assertSuccessful();
        Storage::disk('documents')->assertExists($path);
        $this->travel(91)->days();
        $this->artisan('deliveries:prune-proof-photos')->assertSuccessful();
        Storage::disk('documents')->assertMissing($path);
        $this->assertNull($failure->fresh()?->evidence_path);
        $this->travelBack();

        // Resolving twice is refused.
        $this->as($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/delivery-failures/{$failure->public_id}/resolve", ['outcome' => 'discarded'])
            ->assertStatus(409);
    }

    #[Test]
    public function the_customer_sees_why_their_delivery_failed(): void
    {
        [$driver, $delivery, $order] = $this->arrivedDelivery();

        // No photo needed where taking one would be unsafe.
        $this->report($driver, $delivery, ['reason' => 'unsafe_location'])->assertCreated();

        $fresh = $order->fresh(['items.modifiers', 'branch.restaurant']);
        $shown = CustomerOrderResource::make($fresh ?? $order);

        $this->assertSame('unsafe_location', $shown['delivery_failure']['reason']);
        $this->assertSame(__('Your driver could not safely reach your address.'), $shown['delivery_failure']['message']);
        $this->assertSame('open', $shown['delivery_failure']['status']);
    }

    #[Test]
    public function a_failed_delivery_is_stored_as_a_code_by_the_drivers_login_and_worded_when_shown(): void
    {
        [$driver, $delivery, $order] = $this->arrivedDelivery();

        $this->report($driver, $delivery, ['reason' => 'unsafe_location'])->assertCreated();

        // The history row names the driver's login, like every other writer
        // (audit NF-056), and keeps a code, not an English sentence (NF-054).
        $event = DeliveryEvent::query()->where('delivery_id', $delivery->id)->where('to_stage', 'cancelled')->sole();
        $this->assertSame($driver->user_id, (int) $event->getAttribute('actor_user_id'));
        $this->assertSame('delivery_failed_unsafe_location', $event->getAttribute('reason'));
        $this->assertSame('delivery_failed_unsafe_location', $delivery->fresh()?->cancellation_reason);

        // Worded in the language of the request that reads it.
        $this->as($this->admin)->withHeader('Accept-Language', 'fr')
            ->getJson("/api/v1/admin/deliveries/{$delivery->public_id}")
            ->assertOk()
            ->assertJsonPath('data.cancellation_reason', "Livraison échouée : l'adresse n'était pas sûre d'accès")
            ->assertJsonPath('data.events.'.(DeliveryEvent::query()->where('delivery_id', $delivery->id)->count() - 1).'.reason', "Livraison échouée : l'adresse n'était pas sûre d'accès");
        $this->as($this->admin)->withHeader('Accept-Language', 'en')
            ->getJson("/api/v1/admin/deliveries/{$delivery->public_id}")
            ->assertOk()
            ->assertJsonPath('data.cancellation_reason', 'Delivery failed: the address was not safe to reach');

        // Closing it cancels the order with a code for what happened to the food.
        $failure = DeliveryFailure::query()->sole();
        $this->as($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/delivery-failures/{$failure->public_id}/resolve", ['outcome' => 'discarded'])
            ->assertOk();

        $this->assertSame('delivery_failed_food_discarded', $order->fresh()?->cancellation_reason);
        $this->assertSame('delivery_failed_food_discarded', OrderEvent::query()->where('order_id', $order->id)->where('to_status', 'cancelled')->sole()->getAttribute('reason'));
        $this->as($this->admin)->withHeader('Accept-Language', 'fr')
            ->getJson("/api/v1/admin/orders/{$order->public_id}")
            ->assertOk()
            ->assertJsonPath('data.cancellation_reason', 'Livraison échouée ; la nourriture a été jetée');
    }

    #[Test]
    public function a_driver_cannot_report_another_drivers_delivery(): void
    {
        [, $delivery] = $this->arrivedDelivery();
        $other = Driver::factory()->approved()->create();

        $this->report($other, $delivery, ['reason' => 'other'])->assertNotFound();
    }

    #[Test]
    public function a_kitchen_asks_tastylife_for_another_driver_and_operations_gets_one_urgent_case(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id, 'customer_id' => $this->customerId()]);
        $url = "/api/v1/owner/orders/{$order->public_id}/driver-change";

        // No driver yet: nothing to change.
        $this->actingAs($this->owner)->postJson($url, ['reason' => 'late'])->assertUnprocessable();

        $driver = Driver::factory()->approved()->create();
        Delivery::factory()->forOrder($order)->carriedBy($driver)->create();

        $this->postJson($url, ['reason' => 'nonsense'])->assertUnprocessable();
        $this->postJson($url, ['reason' => 'late', 'note' => 'Stopped for 20 minutes'])->assertStatus(202);
        // Asked twice while the case is open: still one case.
        $this->postJson($url, ['reason' => 'unreachable'])->assertStatus(202);

        $cases = \App\Models\SupportCase::where('order_id', $order->id)->get();
        $this->assertCount(1, $cases);
        $this->assertSame('urgent', $cases[0]->priority);
        $this->assertSame('restaurant', $cases[0]->source);
        $this->assertStringContainsString('Stopped for 20 minutes', (string) $cases[0]->message);
        $this->assertTrue(AuditLog::where('action', 'support.driver_change_asked')->exists());

        // Another restaurant's owner cannot ask.
        $stranger = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => Restaurant::factory()->create()->id, 'user_id' => $stranger->id]);
        $this->actingAs($stranger)->postJson($url, ['reason' => 'late'])->assertNotFound();
    }
}
