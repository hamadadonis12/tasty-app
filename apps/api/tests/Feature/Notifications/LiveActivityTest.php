<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Devices\PushResultHandler;
use App\Application\Notifications\LiveActivities;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\PushGateway;
use App\Infrastructure\Push\KafkaPushGateway;
use App\Jobs\SendLiveActivityUpdate;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Models\LiveActivityToken;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\JsonSchema;
use Tests\TestCase;

/**
 * iPhone Live Activities: the order card on the lock screen and in the
 * Dynamic Island, kept up to date through the push service while the app is
 * closed.
 */
final class LiveActivityTest extends TestCase
{
    use RefreshDatabase;

    /** The Swift ContentState's fields (apps/customer/ios/Shared/OrderActivityAttributes.swift). */
    private const STATE_FIELDS = [
        'restaurant', 'headline', 'status', 'step', 'stepFraction', 'etaFrom', 'etaTo', 'onTime',
        'driverName', 'vehicleModel', 'plate', 'driverAvatar', 'reference', 'deepLink',
    ];

    private const TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private User $user;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $this->user = User::factory()->create();
        $customer = Customer::factory()->create(['user_id' => $this->user->id]);
        $this->order = Order::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => Branch::factory()->create()->id,
            'status' => OrderStatus::Placed,
        ]);
    }

    private function register(?User $as = null, string $token = self::TOKEN, string $language = 'fr', ?Order $order = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->withHeader('Accept-Language', $language)
            ->putJson('/api/v1/customer/orders/'.($order ?? $this->order)->public_id.'/live-activity', [
                'token' => $token,
                'install_id' => 'install-1',
            ]);
    }

    /** A gateway that keeps what it was handed. */
    private function capture(): PushGateway
    {
        return new class implements PushGateway
        {
            /** @var list<array<string, mixed>> */
            public array $sent = [];

            public function publish(string $key, array $notification): void
            {
                $this->sent[] = ['key' => $key] + $notification;
            }

            public function name(): string
            {
                return 'capture';
            }
        };
    }

    #[Test]
    public function the_app_registers_a_cards_token_for_its_own_order_only(): void
    {
        $this->register()->assertNoContent();

        $this->assertDatabaseHas('live_activity_tokens', [
            'order_id' => $this->order->id,
            'user_id' => $this->user->id,
            'install_id' => 'install-1',
            'locale' => 'fr',
        ]);

        // Somebody else's order is not found; a token that is not one is refused.
        $stranger = User::factory()->create();
        Customer::factory()->create(['user_id' => $stranger->id]);
        $this->forgetAuthenticatedUser();
        $this->register($stranger)->assertNotFound();
        $this->forgetAuthenticatedUser();
        $this->register(token: 'not a token')->assertStatus(422);
    }

    #[Test]
    public function a_new_card_on_the_same_phone_replaces_the_old_one(): void
    {
        $this->register()->assertNoContent();
        $this->register(token: str_repeat('b', 64))->assertNoContent();

        $this->assertSame(1, LiveActivityToken::where('order_id', $this->order->id)->count());
        $this->assertDatabaseHas('live_activity_tokens', ['token' => str_repeat('b', 64)]);
    }

    #[Test]
    public function a_finished_order_stores_nothing_and_the_app_can_end_a_card(): void
    {
        $this->register()->assertNoContent();

        $this->actingAs($this->user)
            ->deleteJson('/api/v1/customer/orders/'.$this->order->public_id.'/live-activity', ['token' => self::TOKEN])
            ->assertNoContent();
        $this->assertSame(0, LiveActivityToken::count());

        $this->order->forceFill(['status' => OrderStatus::Delivered])->save();
        $this->register()->assertNoContent();
        $this->assertSame(0, LiveActivityToken::count());
    }

    #[Test]
    public function an_order_moving_queues_an_update_only_when_it_has_a_card(): void
    {
        Queue::fake();

        app(OrderStateMachine::class)->transition($this->order, OrderStatus::Accepted);
        Queue::assertNotPushed(SendLiveActivityUpdate::class);

        $this->register()->assertNoContent();
        app(OrderStateMachine::class)->transition($this->order->refresh(), OrderStatus::Preparing);

        Queue::assertPushed(SendLiveActivityUpdate::class, fn (SendLiveActivityUpdate $job): bool => $job->orderId === $this->order->id);
    }

    #[Test]
    public function the_update_carries_the_cards_content_in_the_phones_language(): void
    {
        $this->register(language: 'fr')->assertNoContent();
        $this->order->forceFill(['status' => OrderStatus::Accepted])->save();

        $gateway = $this->capture();
        (new SendLiveActivityUpdate($this->order->id))->handle($gateway, app(LiveActivities::class));

        $this->assertCount(1, $gateway->sent);
        $message = $gateway->sent[0];
        $this->assertSame('live_activity', $message['data']['type']);
        $this->assertSame('update', $message['data']['event']);
        $this->assertSame('apns', $message['deliveries'][0]['service']);
        $this->assertSame(self::TOKEN, $message['deliveries'][0]['token']);

        $state = json_decode($message['data']['content_state'], true, 8, JSON_THROW_ON_ERROR);
        // The Swift ContentState's fields, in its order, and the order card's words.
        $this->assertSame(self::STATE_FIELDS, array_keys($state));
        $this->assertSame($this->order->branch->restaurant->name, $state['restaurant']);
        $this->assertSame($this->order->branch->restaurant->name.' prépare votre commande', $state['headline']);
        $this->assertSame('accepted', $state['status']);
        $this->assertSame(0, $state['step']);
        $this->assertSame(0.7, $state['stepFraction']);
        $this->assertSame($this->order->reference, $state['reference']);
        $this->assertSame('tastylife://open/order/'.$this->order->public_id, $state['deepLink']);
        // Nothing it was not told: no window, no "on time", no driver yet.
        foreach (['etaFrom', 'etaTo', 'onTime', 'driverName', 'vehicleModel', 'plate', 'driverAvatar'] as $field) {
            $this->assertNull($state[$field], $field);
        }

        // As it travels: valid against the shared message schema.
        $wire = json_decode(KafkaPushGateway::encode(array_diff_key($message, ['key' => true])));
        $wire->id = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
        $this->assertSame([], JsonSchema::events()->errors('push.notification.v1.schema.json', $wire));
    }

    #[Test]
    public function the_end_of_the_order_closes_the_card_and_forgets_the_token(): void
    {
        $this->register()->assertNoContent();
        $this->order->forceFill(['status' => OrderStatus::Delivered])->save();

        $gateway = $this->capture();
        (new SendLiveActivityUpdate($this->order->id))->handle($gateway, app(LiveActivities::class));

        $data = $gateway->sent[0]['data'];
        $this->assertSame('end', $data['event']);
        $this->assertArrayHasKey('dismissal_date', $data);
        $state = json_decode($data['content_state'], true);
        $this->assertSame([2, 1.0], [$state['step'], $state['stepFraction']]);
        $this->assertSame('Livrée', $state['headline']);
        $this->assertNull($state['etaTo']);
        $this->assertSame(0, LiveActivityToken::count());
    }

    #[Test]
    public function a_card_apple_no_longer_knows_is_forgotten(): void
    {
        $this->register()->assertNoContent();
        $token = LiveActivityToken::firstOrFail();

        app(PushResultHandler::class)->handle([
            'device_id' => (int) $token->getKey(),
            'token' => self::TOKEN,
            'service' => 'apns',
            'status' => 'unregistered',
        ]);

        $this->assertSame(0, LiveActivityToken::count());
    }

    #[Test]
    public function on_the_way_the_card_has_the_window_the_driver_and_the_vehicle(): void
    {
        $this->register(language: 'en')->assertNoContent();
        $this->travelTo(CarbonImmutable::parse('2026-12-10T12:30:00Z'));

        $driver = Driver::factory()->create(['user_id' => User::factory()->create(['name' => 'Papy Kabeya'])->id]);
        DriverVehicle::factory()->create(['driver_id' => $driver->id, 'model' => 'TVS Apache', 'plate' => 'KN 1234 AB', 'active' => true]);
        Delivery::factory()->forOrder($this->order)->carriedBy($driver, DeliveryStage::ToCustomer)->create([
            'dropoff_eta_at' => CarbonImmutable::parse('2026-12-10T12:47:00Z'),
        ]);
        $this->order->forceFill(['status' => OrderStatus::PickedUp])->save();

        $gateway = $this->capture();
        (new SendLiveActivityUpdate($this->order->id))->handle($gateway, app(LiveActivities::class));
        $state = json_decode($gateway->sent[0]['data']['content_state'], true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame('Your order is on the way', $state['headline']);
        // The order card's window: 12:40 - 12:55, on time.
        $this->assertSame((float) CarbonImmutable::parse('2026-12-10T12:40:00Z')->getTimestamp(), $state['etaFrom']);
        $this->assertSame((float) CarbonImmutable::parse('2026-12-10T12:55:00Z')->getTimestamp(), $state['etaTo']);
        $this->assertTrue($state['onTime']);
        $this->assertSame([2, 0.5], [$state['step'], $state['stepFraction']]);
        // First name only, and the vehicle from the Drivers module.
        $this->assertSame('Papy', $state['driverName']);
        $this->assertSame('TVS Apache', $state['vehicleModel']);
        $this->assertSame('KN 1234 AB', $state['plate']);
        $this->assertNull($state['driverAvatar']);

        // Past the window: running late.
        $this->travelTo(CarbonImmutable::parse('2026-12-10T13:00:00Z'));
        $late = app(LiveActivities::class)->contentState($this->order->refresh()->load('delivery'), 'fr');
        $this->assertFalse($late['onTime']);
    }

    #[Test]
    public function the_progress_steps_match_the_apps(): void
    {
        // Three parts: sent -> preparing -> on the way -> delivered.
        $this->assertSame([0, 0.35], LiveActivities::step(OrderStatus::Placed, null));
        $this->assertSame([1, 0.65], LiveActivities::step(OrderStatus::Ready, null));
        $this->assertSame([2, 0.25], LiveActivities::step(OrderStatus::PickedUp, null));
        $this->assertSame([2, 0.9], LiveActivities::step(OrderStatus::PickedUp, DeliveryStage::Arrived));
        $this->assertSame([2, 1.0], LiveActivities::step(OrderStatus::Delivered, null));
    }
}
