<?php

declare(strict_types=1);

namespace Tests\Feature\Deliveries;

use App\Application\Deliveries\DeliveryChat;
use App\Domain\Deliveries\DeliveryStage;
use App\Jobs\SendPushNotification;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryChatMessage;
use App\Models\Driver;
use App\Models\Order;
use App\Models\RealtimeEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Chat between an order's customer and its driver (docs/ops/order-chat.md):
 * only the two of them, only around the delivery, numbers hidden, read ticks,
 * the other side told, kept 30 days, support's reading audited.
 */
final class OrderChatTest extends TestCase
{
    use RefreshDatabase;

    private User $customerUser;

    private Customer $customer;

    private Driver $driver;

    private Order $order;

    private Delivery $delivery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();

        $this->customerUser = User::factory()->create(['name' => 'Jérôme Kalala']);
        $this->customer = Customer::factory()->create(['user_id' => $this->customerUser->id, 'name' => 'Jérôme Kalala', 'phone' => '+243850000111']);
        $this->driver = Driver::factory()->readyInGombe()->create();
        $this->driver->user->forceFill(['name' => 'Patrick Mbala', 'phone' => '+243850000222'])->save();

        $this->order = Order::factory()->create(['customer_id' => $this->customer->id, 'status' => 'picked_up']);
        $this->delivery = Delivery::factory()->forOrder($this->order)->create([
            'driver_id' => $this->driver->id,
            'stage' => DeliveryStage::ToCustomer,
            'assigned_at' => now()->subMinutes(10),
        ]);
    }

    private function customerPath(string $suffix = ''): string
    {
        return "/api/v1/customer/orders/{$this->order->public_id}/chat{$suffix}";
    }

    private function driverPath(string $suffix = ''): string
    {
        return "/api/v1/driver/delivery/{$this->delivery->public_id}/chat{$suffix}";
    }

    #[Test]
    public function customer_and_driver_write_to_each_other_and_see_only_first_names(): void
    {
        $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'Hello, the blue gate'])
            ->assertCreated()
            ->assertJsonPath('data.from', 'customer')
            ->assertJsonPath('data.mine', true)
            ->assertJsonPath('data.text', 'Hello, the blue gate');

        $this->actingAs($this->driver->user)->postJson($this->driverPath(), ['quick_reply' => 'on_my_way'])
            ->assertCreated()
            ->assertJsonPath('data.quick_reply', 'on_my_way')
            ->assertJsonPath('data.text', 'On my way');

        $customerView = $this->actingAs($this->customerUser)->getJson($this->customerPath())->assertOk()
            ->assertJsonPath('data.open', true)
            ->assertJsonPath('data.me', 'customer')
            ->assertJsonPath('data.other.first_name', 'Patrick')
            ->assertJsonPath('data.unread', 1)
            ->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.1.mine', false);

        $this->actingAs($this->driver->user)->getJson($this->driverPath())->assertOk()
            ->assertJsonPath('data.other.first_name', 'Jérôme')
            ->assertJsonPath('data.unread', 1);

        foreach (['+243850000111', '+243850000222', 'Mbala', 'Kalala'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $customerView->getContent());
        }

        // Only the newer messages with ?after.
        $first = (int) $customerView->json('data.messages.0.id');
        $this->actingAs($this->customerUser)->getJson($this->customerPath('?after='.$first))->assertOk()
            ->assertJsonCount(1, 'data.messages');
    }

    #[Test]
    public function the_text_is_encrypted_at_rest(): void
    {
        $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'Second floor please'])->assertCreated();

        $stored = (string) DB::table('delivery_chat_messages')->value('body');
        $this->assertStringNotContainsString('Second floor', $stored);
        $this->assertSame('Second floor please', DeliveryChatMessage::query()->firstOrFail()->body);
    }

    #[Test]
    public function phone_numbers_and_emails_typed_into_a_message_are_hidden(): void
    {
        $this->actingAs($this->driver->user)->postJson($this->driverPath(), [
            'text' => 'Call me on +243 81 234 5678 or 0812-345-678, or mail patrick.m@example.cd',
        ])->assertCreated()
            ->assertJsonPath('data.masked', true)
            ->assertJsonPath('data.text', 'Call me on ••• or •••, or mail •••');

        // References, prices and house numbers are left alone.
        [$text, $masked] = DeliveryChat::mask('Order TL-1042, 15 000 FC, house 12');
        $this->assertFalse($masked);
        $this->assertSame('Order TL-1042, 15 000 FC, house 12', $text);

        [$text, $masked] = DeliveryChat::mask('write to jerome (at) mail (dot) com');
        $this->assertTrue($masked);
        $this->assertStringNotContainsString('mail', str_replace('write', '', $text));
    }

    #[Test]
    public function read_ticks_and_typing_reach_the_other_side_on_its_own_channel(): void
    {
        $sent = $this->actingAs($this->driver->user)->postJson($this->driverPath(), ['text' => "I'm here"])->assertCreated();

        // A message is not stored in the event feed (socket only), and the
        // push reaches the customer even with the app closed.
        $this->assertSame(0, RealtimeEvent::query()->where('type', 'chat.message')->count());

        $this->actingAs($this->customerUser)->postJson($this->customerPath('/read'), ['up_to' => $sent->json('data.id')])
            ->assertOk()->assertJsonPath('data.unread', 0);

        $this->actingAs($this->driver->user)->getJson($this->driverPath())->assertOk()
            ->assertJsonPath('data.messages.0.read_at', fn ($v) => is_string($v));

        $this->actingAs($this->customerUser)->postJson($this->customerPath('/typing'))->assertOk();
    }

    #[Test]
    public function the_other_side_gets_a_push_with_the_first_name(): void
    {
        $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['quick_reply' => 'leave_at_door'])->assertCreated();

        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job): bool => $job->userId === $this->driver->user_id
            && $job->app === 'driver'
            && $job->replace['name'] === 'Jérôme'
            && $job->data['type'] === 'chat.message'
            && $job->data['order_id'] === $this->order->public_id);

        // Not kept in the inbox: a chat message is not a notification to keep.
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $this->driver->user_id]);
    }

    #[Test]
    public function a_resent_message_is_kept_once(): void
    {
        $id = (string) Str::uuid();

        $a = $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'Hi', 'client_id' => $id])->assertCreated();
        $b = $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'Hi', 'client_id' => $id])->assertCreated();

        $this->assertSame($a->json('data.id'), $b->json('data.id'));
        $this->assertSame(1, DeliveryChatMessage::query()->count());
    }

    #[Test]
    public function nobody_else_can_read_or_write(): void
    {
        $stranger = User::factory()->create();
        Customer::factory()->create(['user_id' => $stranger->id]);
        $this->actingAs($stranger)->getJson($this->customerPath())->assertNotFound();
        $this->actingAs($stranger)->postJson($this->customerPath(), ['text' => 'hi'])->assertNotFound();

        $otherDriver = Driver::factory()->readyInGombe()->create();
        $this->actingAs($otherDriver->user)->getJson($this->driverPath())->assertNotFound();

        // A driver the order was taken from loses the chat.
        $this->delivery->forceFill(['stage' => DeliveryStage::Reassigned])->save();
        $this->actingAs($this->driver->user)->postJson($this->driverPath(), ['text' => 'hi'])
            ->assertStatus(409)->assertJsonPath('error.code', 'CHAT_NOT_ALLOWED')
            ->assertJsonPath('error.details.reason', 'not_party');
    }

    #[Test]
    public function an_order_without_a_driver_has_nobody_to_write_to(): void
    {
        $this->delivery->forceFill(['driver_id' => null, 'stage' => DeliveryStage::OfferPending])->save();

        $this->actingAs($this->customerUser)->getJson($this->customerPath())
            ->assertStatus(409)->assertJsonPath('error.details.reason', 'no_driver');
    }

    #[Test]
    public function the_chat_closes_thirty_minutes_after_delivery(): void
    {
        $this->delivery->forceFill(['stage' => DeliveryStage::Delivered, 'delivered_at' => now()->subMinutes(20)])->save();
        $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'Thanks!'])->assertCreated();

        $this->travel(11)->minutes();

        $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'Again'])
            ->assertStatus(409)->assertJsonPath('error.details.reason', 'window_closed');
        $this->actingAs($this->driver->user)->getJson($this->driverPath())
            ->assertStatus(409)->assertJsonPath('error.details.reason', 'window_closed');
    }

    #[Test]
    public function a_quick_reply_must_be_one_of_that_sides_list(): void
    {
        // "Leave it at the door" is the customer's, not the driver's.
        $this->actingAs($this->driver->user)->postJson($this->driverPath(), ['quick_reply' => 'leave_at_door'])
            ->assertStatus(422);
        $this->actingAs($this->driver->user)->postJson($this->driverPath(), ['text' => str_repeat('a', 501)])
            ->assertStatus(422);
        $this->actingAs($this->driver->user)->postJson($this->driverPath(), [])->assertStatus(422);
    }

    #[Test]
    public function messages_are_deleted_after_thirty_days(): void
    {
        $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'Old'])->assertCreated();
        DeliveryChatMessage::query()->update(['created_at' => now()->subDays(31)]);
        $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'New'])->assertCreated();

        $this->artisan('chat:prune')->assertSuccessful();

        $this->assertSame(['New'], DeliveryChatMessage::query()->get()->pluck('body')->all());
    }

    #[Test]
    public function support_reads_an_orders_chat_and_the_reading_is_audited(): void
    {
        $this->actingAs($this->customerUser)->postJson($this->customerPath(), ['text' => 'Where are you?'])->assertCreated();
        $this->actingAs($this->driver->user)->postJson($this->driverPath(), ['quick_reply' => 'outside'])->assertCreated();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$this->order->public_id}/chat?reason=Customer+complaint")
            ->assertOk()
            ->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.0.sender_name', 'Jérôme')
            ->assertJsonPath('data.messages.1.sender_name', 'Patrick')
            ->assertJsonPath('data.messages.1.text', "I'm outside");

        $log = AuditLog::query()->where('action', 'chat.viewed')->firstOrFail();
        $this->assertSame($admin->id, (int) $log->getAttribute('actor_id'));

        // Not for someone without access to orders.
        $this->actingAs($this->customerUser)->getJson("/api/v1/admin/orders/{$this->order->public_id}/chat")->assertForbidden();
    }

    #[Test]
    public function the_switch_turns_the_chat_off(): void
    {
        config(['features.flags.order-chat.rollout_percent' => 0]);

        $this->actingAs($this->customerUser)->getJson($this->customerPath())->assertNotFound();
    }

    #[Test]
    public function the_order_and_the_delivery_carry_the_unread_badge(): void
    {
        $this->actingAs($this->driver->user)->postJson($this->driverPath(), ['quick_reply' => 'outside'])->assertCreated();
        $this->actingAs($this->driver->user)->postJson($this->driverPath(), ['text' => 'Blue gate?'])->assertCreated();

        $this->actingAs($this->customerUser)->getJson("/api/v1/customer/orders/{$this->order->public_id}/tracking")
            ->assertOk()
            ->assertJsonPath('data.chat.available', true)
            ->assertJsonPath('data.chat.unread', 2);

        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/delivery/current')
            ->assertOk()
            ->assertJsonPath('data.delivery.chat.available', true)
            ->assertJsonPath('data.delivery.chat.unread', 0);

        $last = (int) DeliveryChatMessage::query()->max('id');
        $this->actingAs($this->customerUser)->postJson($this->customerPath('/read'), ['up_to' => $last])->assertOk();
        $this->actingAs($this->customerUser)->getJson("/api/v1/customer/orders/{$this->order->public_id}/tracking")
            ->assertJsonPath('data.chat.unread', 0);

        // Past the window after delivery: no button any more.
        $this->delivery->forceFill(['stage' => DeliveryStage::Delivered, 'delivered_at' => now()->subMinutes(31)])->save();
        $this->order->forceFill(['status' => 'delivered', 'delivered_at' => now()->subMinutes(31)])->save();
        $after = $this->actingAs($this->customerUser)->getJson("/api/v1/customer/orders/{$this->order->public_id}/tracking")->assertOk();
        $this->assertNotTrue($after->json('data.chat.available'));
    }
}
