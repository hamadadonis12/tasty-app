<?php

declare(strict_types=1);

namespace Tests\Feature\Deliveries;

use App\Application\Deliveries\CallIceServers;
use App\Application\Devices\PushResultHandler;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Providers\PushGateway;
use App\Jobs\SendCallPush;
use App\Models\AuditLog;
use App\Models\CallSession;
use App\Models\CallSignal;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\JsonSchema;
use Tests\TestCase;

/**
 * In-app calls between an order's customer and its driver
 * (docs/ops/in-app-calls.md): only the two of them, only around the
 * delivery, one at a time, everything audited, no phone number anywhere,
 * and relay passwords that expire.
 */
final class InAppCallsTest extends TestCase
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

    private function customerCalls(): TestResponse
    {
        return $this->actingAs($this->customerUser)->postJson("/api/v1/customer/orders/{$this->order->public_id}/calls");
    }

    private function driverCalls(?Delivery $delivery = null, ?Driver $driver = null): TestResponse
    {
        $driver ??= $this->driver;

        return $this->actingAs($driver->user)->postJson('/api/v1/driver/delivery/'.($delivery ?? $this->delivery)->public_id.'/calls');
    }

    // --- Who may call -------------------------------------------------------

    #[Test]
    public function the_customer_calls_the_driver_of_their_order_and_sees_only_a_first_name(): void
    {
        $response = $this->customerCalls()->assertCreated();

        $response->assertJsonPath('data.status', 'ringing')
            ->assertJsonPath('data.direction', 'outgoing')
            ->assertJsonPath('data.me', 'customer')
            ->assertJsonPath('data.other.role', 'driver')
            ->assertJsonPath('data.other.first_name', 'Patrick')
            ->assertJsonPath('data.order_id', $this->order->public_id)
            ->assertJsonPath('data.delivery_id', null);

        // No phone number, no surname, in anything either side is sent.
        $body = (string) $response->getContent();
        foreach (['+243850000111', '+243850000222', '850000', 'Mbala', 'Kalala'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }

        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->userId === $this->driver->user_id
            && $job->app === 'driver' && $job->type === 'call.incoming' && $job->data['caller_name'] === 'Jérôme');
    }

    #[Test]
    public function the_driver_calls_the_customer_and_the_customer_sees_it_ringing(): void
    {
        $call = $this->driverCalls()->assertCreated()
            ->assertJsonPath('data.other.first_name', 'Jérôme')
            ->assertJsonPath('data.delivery_id', $this->delivery->public_id)
            ->json('data.id');

        $this->actingAs($this->customerUser)->getJson('/api/v1/calls/current')->assertOk()
            ->assertJsonPath('data.id', $call)
            ->assertJsonPath('data.direction', 'incoming')
            ->assertJsonPath('data.other.first_name', 'Patrick');

        $body = (string) $this->actingAs($this->customerUser)->getJson("/api/v1/calls/{$call}")->getContent();
        $this->assertStringNotContainsString('850000', $body);
    }

    #[Test]
    public function nobody_else_can_start_join_or_read_a_call(): void
    {
        $stranger = Customer::factory()->create(['user_id' => User::factory()->create()->id]);
        $this->actingAs($stranger->user)->postJson("/api/v1/customer/orders/{$this->order->public_id}/calls")->assertNotFound();

        $otherDriver = Driver::factory()->readyInGombe()->create();
        $this->driverCalls(driver: $otherDriver)->assertNotFound();

        $call = $this->customerCalls()->assertCreated()->json('data.id');

        foreach ([$stranger->user, $otherDriver->user] as $outsider) {
            $this->actingAs($outsider)->getJson("/api/v1/calls/{$call}")->assertNotFound();
            $this->actingAs($outsider)->postJson("/api/v1/calls/{$call}/accept")->assertNotFound();
            $this->actingAs($outsider)->postJson("/api/v1/calls/{$call}/end")->assertNotFound();
            $this->actingAs($outsider)->getJson("/api/v1/calls/{$call}/signals")->assertNotFound();
            $this->actingAs($outsider)->postJson("/api/v1/calls/{$call}/signals", ['signals' => [['kind' => 'offer', 'payload' => 'v=0']]])->assertNotFound();
            $this->actingAs($outsider)->getJson('/api/v1/calls/current')->assertOk()->assertJsonPath('data', null);
        }
    }

    #[Test]
    public function a_driver_the_order_was_taken_from_can_no_longer_call(): void
    {
        $this->delivery->forceFill(['stage' => DeliveryStage::Reassigned])->save();

        $this->driverCalls()->assertStatus(409)
            ->assertJsonPath('error.code', 'CALL_NOT_ALLOWED')
            ->assertJsonPath('error.details.reason', 'not_party');
    }

    #[Test]
    public function an_order_without_a_driver_has_nobody_to_call(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->customer->id]);
        Delivery::factory()->forOrder($order)->create(['stage' => DeliveryStage::OfferPending]);

        $this->actingAs($this->customerUser)->postJson("/api/v1/customer/orders/{$order->public_id}/calls")
            ->assertStatus(409)->assertJsonPath('error.details.reason', 'no_driver');
    }

    // --- When ---------------------------------------------------------------

    #[Test]
    public function calls_are_allowed_up_to_thirty_minutes_after_delivery_and_not_later(): void
    {
        $this->delivery->forceFill(['stage' => DeliveryStage::Delivered, 'delivered_at' => now()->subMinutes(29)])->save();
        $call = $this->customerCalls()->assertCreated()->json('data.id');
        $this->actingAs($this->customerUser)->postJson("/api/v1/calls/{$call}/end")->assertOk();

        $this->delivery->forceFill(['delivered_at' => now()->subMinutes(31)])->save();
        $this->customerCalls()->assertStatus(409)->assertJsonPath('error.details.reason', 'window_closed');
        $this->driverCalls()->assertStatus(409)->assertJsonPath('error.details.reason', 'window_closed');

        // Cancelled: the same half hour.
        $this->delivery->forceFill(['stage' => DeliveryStage::Cancelled, 'cancelled_at' => now()->subMinutes(5)])->save();
        $this->driverCalls()->assertCreated();
    }

    #[Test]
    public function the_switch_stops_new_calls(): void
    {
        config(['features.flags.in-app-calls.rollout_percent' => 0]);

        $this->customerCalls()->assertNotFound();
        $this->assertSame(0, CallSession::count());
    }

    #[Test]
    public function one_call_at_a_time(): void
    {
        $this->customerCalls()->assertCreated();

        $this->driverCalls()->assertStatus(409)->assertJsonPath('error.details.reason', 'busy');
        $this->customerCalls()->assertStatus(409)->assertJsonPath('error.details.reason', 'busy');
        $this->assertSame(1, CallSession::count());
    }

    // --- Answering, ending, the record --------------------------------------

    #[Test]
    public function an_answered_call_keeps_who_when_and_how_long_and_is_audited(): void
    {
        $call = $this->customerCalls()->json('data.id');

        // Only the person being called can answer.
        $this->actingAs($this->customerUser)->postJson("/api/v1/calls/{$call}/accept")
            ->assertStatus(409)->assertJsonPath('error.details.reason', 'not_callee');

        $this->travel(5)->seconds();
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/accept")->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->travel(95)->seconds();
        $this->actingAs($this->customerUser)->postJson("/api/v1/calls/{$call}/end")->assertOk()
            ->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.duration_seconds', 95);

        $row = CallSession::sole();
        $this->assertSame('customer', $row->getAttribute('caller_role'));
        $this->assertSame($this->customerUser->id, $row->getAttribute('caller_user_id'));
        $this->assertSame($this->driver->user_id, $row->getAttribute('callee_user_id'));
        $this->assertSame('customer', $row->getAttribute('ended_by'));
        $this->assertSame('hangup', $row->getAttribute('end_reason'));

        $this->assertSame(['call.started', 'call.answered', 'call.ended'], AuditLog::query()
            ->where('subject_type', CallSession::class)->orderBy('id')->pluck('action')->all());
        $this->assertSame(95, AuditLog::where('action', 'call.ended')->sole()->after['duration_seconds']);

        // Ending twice changes nothing.
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/end")->assertOk()
            ->assertJsonPath('data.duration_seconds', 95);
    }

    #[Test]
    public function declined_cancelled_and_unanswered_calls_say_so_and_stop_the_ringing(): void
    {
        $declined = $this->customerCalls()->json('data.id');
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$declined}/decline")->assertOk()
            ->assertJsonPath('data.status', 'declined');

        $cancelled = $this->customerCalls()->json('data.id');
        $this->actingAs($this->customerUser)->postJson("/api/v1/calls/{$cancelled}/end")->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $missed = $this->driverCalls()->json('data.id');
        $this->travel(config('calls.ring_seconds') + 1)->seconds();
        $this->artisan('calls:expire')->assertSuccessful();
        $this->assertSame('missed', CallSession::where('public_id', $missed)->value('status'));
        $this->actingAs($this->customerUser)->postJson("/api/v1/calls/{$missed}/accept")
            ->assertStatus(409)->assertJsonPath('error.details.reason', 'not_ringing');

        // Each one told the phones being rung to stop.
        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->type === 'call.ended' && $job->data['call_id'] === $missed && $job->app === 'customer');
        Queue::assertPushed(SendCallPush::class, fn (SendCallPush $job): bool => $job->type === 'call.ended' && $job->data['call_id'] === $cancelled);
    }

    #[Test]
    public function a_call_nobody_hung_up_is_closed_after_the_longest_allowed(): void
    {
        $call = $this->customerCalls()->json('data.id');
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/accept")->assertOk();

        $this->travel(config('calls.max_minutes') + 1)->minutes();
        $this->artisan('calls:expire')->assertSuccessful();

        $row = CallSession::sole();
        $this->assertSame('ended', $row->getAttribute('status'));
        $this->assertSame('timeout', $row->getAttribute('end_reason'));
        $this->assertSame('system', $row->getAttribute('ended_by'));
    }

    // --- Signalling ---------------------------------------------------------

    #[Test]
    public function each_side_reads_only_the_other_sides_messages_and_they_are_deleted_at_the_end(): void
    {
        $call = $this->customerCalls()->json('data.id');
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/accept")->assertOk();

        $this->actingAs($this->customerUser)->postJson("/api/v1/calls/{$call}/signals", ['signals' => [
            ['kind' => 'offer', 'payload' => '{"sdp":"v=0 offer","type":"offer"}'],
            ['kind' => 'candidate', 'payload' => '{"candidate":"candidate:1 1 udp 1 192.0.2.1 5000 typ host"}'],
        ]])->assertCreated()->assertJsonPath('data.accepted', 2);

        // The sender does not get its own messages back.
        $this->actingAs($this->customerUser)->getJson("/api/v1/calls/{$call}/signals")->assertOk()
            ->assertJsonCount(0, 'data.signals');

        $read = $this->actingAs($this->driver->user)->getJson("/api/v1/calls/{$call}/signals")->assertOk()
            ->assertJsonCount(2, 'data.signals')
            ->assertJsonPath('data.signals.0.kind', 'offer')
            ->assertJsonPath('data.call.status', 'active');

        $this->actingAs($this->driver->user)->getJson("/api/v1/calls/{$call}/signals?after=".$read->json('data.last_id'))
            ->assertJsonCount(0, 'data.signals');

        // Bad kinds and oversized messages are refused.
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/signals", ['signals' => [['kind' => 'audio', 'payload' => 'x']]])->assertUnprocessable();
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/signals", ['signals' => [['kind' => 'answer', 'payload' => str_repeat('a', 12001)]]])->assertUnprocessable();

        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/end")->assertOk();
        $this->assertSame(0, CallSignal::count(), 'Network addresses outlived the call.');

        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/signals", ['signals' => [['kind' => 'answer', 'payload' => 'x']]])
            ->assertStatus(409)->assertJsonPath('error.details.reason', 'ended');
    }

    #[Test]
    public function starting_calls_is_rate_limited(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $call = $this->customerCalls()->assertCreated()->json('data.id');
            $this->actingAs($this->customerUser)->postJson("/api/v1/calls/{$call}/end")->assertOk();
        }

        $this->customerCalls()->assertStatus(429);
    }

    // --- The relay's passwords ----------------------------------------------

    #[Test]
    public function relay_passwords_follow_coturns_scheme_and_expire(): void
    {
        config(['calls.turn' => ['host' => 'turn.tastylife.test', 'port' => 3478, 'tls_port' => 5349, 'secret' => 'shared-secret', 'ttl_seconds' => 600]]);
        $this->freezeTime();

        $connection = $this->customerCalls()->assertCreated()->json('data.connection');

        $this->assertTrue($connection['relay']);
        $this->assertSame(now()->addSeconds(600)->toIso8601String(), $connection['expires_at']);
        $this->assertSame(['stun:turn.tastylife.test:3478'], $connection['ice_servers'][0]['urls']);

        $turn = $connection['ice_servers'][1];
        $this->assertSame([
            'turn:turn.tastylife.test:3478?transport=udp',
            'turn:turn.tastylife.test:3478?transport=tcp',
            'turns:turn.tastylife.test:5349?transport=tcp',
        ], $turn['urls']);

        // username "<expiry>:<tag>", password base64(HMAC-SHA1(secret, username)):
        // what coturn computes with --use-auth-secret.
        [$expiry, $tag] = explode(':', $turn['username']);
        $this->assertSame(now()->addSeconds(600)->getTimestamp(), (int) $expiry);
        $this->assertSame(base64_encode(hash_hmac('sha1', $turn['username'], 'shared-secret', true)), $turn['credential']);

        // The tag is not the account id.
        $this->assertNotSame((string) $this->customerUser->id, $tag);
        $this->assertStringNotContainsString((string) $this->customerUser->public_id, $turn['username']);

        // A password made later expires later; a call over has none.
        $this->travel(5)->minutes();
        $later = app(CallIceServers::class)->for($this->customerUser);
        $this->assertSame(now()->addSeconds(600)->getTimestamp(), (int) explode(':', $later['ice_servers'][1]['username'])[0]);
    }

    #[Test]
    public function without_a_tls_port_no_turns_address_is_offered(): void
    {
        // TURN over TLS is off unless TURN_TLS_PORT is set (close-out).
        config(['calls.turn' => ['host' => 'turn.tastylife.test', 'port' => 3478, 'tls_port' => 0, 'secret' => 'shared-secret', 'ttl_seconds' => 600]]);

        $urls = $this->customerCalls()->assertCreated()->json('data.connection.ice_servers.1.urls');

        $this->assertSame(['turn:turn.tastylife.test:3478?transport=udp', 'turn:turn.tastylife.test:3478?transport=tcp'], $urls);
    }

    #[Test]
    public function without_a_relay_configured_the_app_is_told_so(): void
    {
        config(['calls.turn.host' => '', 'calls.turn.secret' => '']);

        $this->customerCalls()->assertCreated()
            ->assertJsonPath('data.connection.relay', false)
            ->assertJsonPath('data.connection.ice_servers', []);
    }

    // --- Ringing a closed app -----------------------------------------------

    #[Test]
    public function an_iphone_rings_through_pushkit_and_other_phones_through_firebase_or_huawei(): void
    {
        $user = $this->driver->user;
        $iphone = DeviceToken::create(['user_id' => $user->id, 'app' => 'driver', 'install_id' => 'iphone-1', 'platform' => 'ios', 'token' => 'fcm-ios', 'push_service' => 'fcm', 'locale' => 'fr', 'last_seen_at' => now()]);
        $iphone->forceFill(['voip_token' => 'abcdef0123'])->save();
        DeviceToken::create(['user_id' => $user->id, 'app' => 'driver', 'install_id' => 'android-1', 'platform' => 'android', 'token' => 'fcm-android', 'push_service' => 'fcm', 'locale' => 'en', 'last_seen_at' => now()]);
        DeviceToken::create(['user_id' => $user->id, 'app' => 'driver', 'install_id' => 'huawei-1', 'platform' => 'huawei', 'token' => 'hms-token', 'push_service' => 'hms', 'locale' => 'fr', 'last_seen_at' => now()]);
        // The person's other app does not ring.
        DeviceToken::create(['user_id' => $user->id, 'app' => 'customer', 'install_id' => 'other-app', 'platform' => 'android', 'token' => 'fcm-other', 'push_service' => 'fcm', 'locale' => 'fr', 'last_seen_at' => now()]);

        $published = [];
        $this->app->instance(PushGateway::class, new class($published) implements PushGateway
        {
            public function __construct(public array &$published) {}

            public function publish(string $key, array $notification): void
            {
                $this->published[] = $notification;
            }

            public function name(): string
            {
                return 'test';
            }
        });

        (new SendCallPush($user->id, 'driver', 'call.incoming', ['call_id' => 'c-1', 'caller' => 'customer', 'caller_name' => 'Jérôme', 'order_reference' => 'TL-1'], now()->addSeconds(45)->toIso8601String()))
            ->handle(app(PushGateway::class));

        $message = $published[0];
        $this->assertSame([], JsonSchema::events()->errors('push.notification.v1.schema.json', json_decode((string) json_encode($message), true)));
        $this->assertSame('call.incoming', $message['data']['type']);
        $this->assertSame([
            ['apns_voip', 'abcdef0123', 'Jérôme vous appelle au sujet de la commande TL-1.'],
            ['fcm', 'fcm-android', 'Jérôme is calling you about order TL-1.'],
            ['hms', 'hms-token', 'Jérôme vous appelle au sujet de la commande TL-1.'],
        ], array_map(fn (array $d): array => [$d['service'], $d['token'], $d['body']], $message['deliveries']));
        // It goes stale when the ringing stops.
        $this->assertLessThanOrEqual(now()->addSeconds(46)->getTimestamp(), strtotime($message['expires_at']));

        // Stopping the ringing never uses PushKit: Apple requires every
        // PushKit push to show a call.
        (new SendCallPush($user->id, 'driver', 'call.ended', ['call_id' => 'c-1', 'status' => 'cancelled'], now()->addMinutes(2)->toIso8601String()))
            ->handle(app(PushGateway::class));
        $this->assertSame(['fcm', 'fcm', 'hms'], array_column($published[1]['deliveries'], 'service'));
        $this->assertSame(['fcm-ios', 'fcm-android', 'hms-token'], array_column($published[1]['deliveries'], 'token'));

        // A ring that waited too long in the queue is not sent at all.
        (new SendCallPush($user->id, 'driver', 'call.incoming', ['call_id' => 'c-2'], now()->subSecond()->toIso8601String()))
            ->handle(app(PushGateway::class));
        $this->assertCount(2, $published);
    }

    #[Test]
    public function an_iphone_registers_its_call_push_token_and_apple_can_retire_it(): void
    {
        $this->actingAs($this->customerUser)->postJson('/api/v1/devices', [
            'app' => 'customer', 'install_id' => 'install-ios-1', 'platform' => 'ios', 'push_token' => 'fcm-1', 'voip_token' => 'a1b2c3',
        ])->assertCreated();

        $device = DeviceToken::where('install_id', 'install-ios-1')->sole();
        $this->assertSame('a1b2c3', $device->getAttribute('voip_token'));
        $this->assertArrayNotHasKey('voip_token', $device->toArray());

        // A later registration without it keeps it.
        $this->actingAs($this->customerUser)->postJson('/api/v1/devices', ['app' => 'customer', 'install_id' => 'install-ios-1', 'platform' => 'ios', 'push_token' => 'fcm-1'])->assertCreated();
        $this->assertSame('a1b2c3', $device->fresh()->getAttribute('voip_token'));

        // Not a hexadecimal token: refused.
        $this->actingAs($this->customerUser)->postJson('/api/v1/devices', ['app' => 'customer', 'install_id' => 'install-ios-1', 'platform' => 'ios', 'voip_token' => 'not hex'])->assertUnprocessable();

        app(PushResultHandler::class)->handle(['device_id' => $device->id, 'token' => 'a1b2c3', 'service' => 'apns_voip', 'status' => 'unregistered']);
        $this->assertNull($device->fresh()->getAttribute('voip_token'));
        $this->assertSame('fcm-1', $device->fresh()->getAttribute('token'), 'The ordinary push token stays.');
    }

    // --- The console --------------------------------------------------------

    #[Test]
    public function the_console_lists_an_orders_calls_without_numbers_or_recordings(): void
    {
        $call = $this->driverCalls()->json('data.id');
        $this->actingAs($this->customerUser)->postJson("/api/v1/calls/{$call}/accept")->assertOk();
        $this->travel(40)->seconds();
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call}/end")->assertOk();

        $admin = User::factory()->admin()->create();
        $response = $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$this->order->public_id}/calls")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.caller', 'driver')
            ->assertJsonPath('data.0.caller_name', 'Patrick')
            ->assertJsonPath('data.0.callee_name', 'Jérôme')
            ->assertJsonPath('data.0.status', 'ended')
            ->assertJsonPath('data.0.duration_seconds', 40);
        $this->assertStringNotContainsString('850000', (string) $response->getContent());

        $this->actingAs(User::factory()->create())->getJson("/api/v1/admin/orders/{$this->order->public_id}/calls")->assertForbidden();
        $this->actingAs($this->customerUser)->getJson("/api/v1/admin/orders/{$this->order->public_id}/calls")->assertForbidden();
    }
}
