<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Notifications\LiveActivities;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\OrderStatus;
use App\Jobs\SendLiveActivityUpdate;
use App\Jobs\SendPushNotification;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeviceToken;
use App\Models\LiveActivityToken;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The order card on a closed phone stays current between events
 * (docs/ops/live-updates.md): "running late" once the window has passed, a
 * new estimate, a missed event - none of them is a status change, so the
 * minute sweep (orders:refresh-live-cards) sends them. And every order push
 * carries the card's state for an iPhone's home screen widget.
 */
final class LiveCardSweepTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'UTC'));

        $this->user = User::factory()->create();
        $customer = Customer::factory()->create(['user_id' => $this->user->id]);
        $this->order = Order::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => Branch::factory()->create()->id,
            'status' => OrderStatus::PickedUp,
            'placed_at' => now()->subMinutes(30),
        ]);
        Delivery::factory()->create(['order_id' => $this->order->id, 'dropoff_eta_at' => now()->addMinutes(10)]);
        LiveActivityToken::query()->create([
            'order_id' => $this->order->id,
            'user_id' => $this->user->id,
            'install_id' => 'install-1',
            'token' => str_repeat('a', 64),
            'locale' => 'fr',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function running_late_reaches_the_closed_phones_without_any_event(): void
    {
        Queue::fake();

        // First sight: only noted (its last event already sent it).
        $this->artisan('orders:refresh-live-cards')->assertSuccessful();
        Queue::assertNothingPushed();

        // Nothing changed: nothing sent.
        Carbon::setTestNow(now()->addMinute());
        $this->artisan('orders:refresh-live-cards')->assertSuccessful();
        Queue::assertNothingPushed();

        // The window has passed: the card now says "Running late".
        Carbon::setTestNow(now()->addMinutes(30));
        $this->artisan('orders:refresh-live-cards')->assertSuccessful();

        Queue::assertPushed(SendLiveActivityUpdate::class, fn (SendLiveActivityUpdate $job): bool => $job->orderId === $this->order->id);
        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job): bool => $job->userId === $this->user->id
            && $job->data['type'] === LiveActivities::CARD_TYPE
            && $job->title === '' && $job->body === '');

        // Sent once, not every minute after.
        Queue::fake();
        Carbon::setTestNow(now()->addMinute());
        $this->artisan('orders:refresh-live-cards')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_new_estimate_is_sent_and_an_event_already_sent_is_not_sent_twice(): void
    {
        Queue::fake();
        $this->artisan('orders:refresh-live-cards')->assertSuccessful();

        Delivery::query()->where('order_id', $this->order->id)->update(['dropoff_eta_at' => now()->addMinutes(25)]);
        $this->artisan('orders:refresh-live-cards')->assertSuccessful();
        Queue::assertPushed(SendLiveActivityUpdate::class, 1);

        // A status change sends the card through its event; the sweep then
        // has nothing new to send.
        Queue::fake();
        app(LiveActivities::class)->remember((int) $this->order->id);
        $this->artisan('orders:refresh-live-cards')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    #[Test]
    public function an_order_push_carries_the_card_state_for_an_iphone_widget(): void
    {
        DeviceToken::query()->create([
            'user_id' => $this->user->id, 'token' => 'fcm-ios', 'platform' => 'ios', 'app' => 'customer', 'locale' => 'fr', 'last_seen_at' => now(),
        ]);

        $data = app(LiveActivities::class)->pushData($this->order->fresh(['delivery', 'branch.restaurant', 'customer']), 'order.changed', 'picked_up');

        $this->assertSame('order.changed', $data['type']);
        $state = json_decode($data['card_state'], true);
        $this->assertSame('picked_up', $state['status']);
        $this->assertSame([2, 0.25], [$state['step'], $state['stepFraction']]);
        $this->assertNotNull($state['etaTo']);
        // In the language of the customer's iPhone.
        $this->assertSame('Votre commande est en route', $state['headline']);
    }

    #[Test]
    public function the_status_push_keeps_the_card_state_out_of_the_inbox(): void
    {
        DeviceToken::query()->create([
            'user_id' => $this->user->id, 'token' => 'fcm-ios', 'platform' => 'ios', 'app' => 'customer', 'locale' => 'fr', 'last_seen_at' => now(),
        ]);
        Queue::fake();

        $order = Order::query()->findOrFail($this->order->id);
        $order->forceFill(['status' => OrderStatus::Dispatched])->save();
        app(OrderStateMachine::class)->transition($order, OrderStatus::PickedUp, null);

        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job): bool => $job->data['type'] === 'order.changed' && isset($job->data['card_state']));
        $inbox = (string) \DB::table('user_notifications')->where('user_id', $this->user->id)->latest('id')->value('data');
        $this->assertStringNotContainsString('card_state', $inbox);
    }
}
