<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Devices\PushResultHandler;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\PushGateway;
use App\Domain\Providers\PushSender;
use App\Infrastructure\Push\DirectPushGateway;
use App\Infrastructure\Push\FcmPushSender;
use App\Infrastructure\Push\LoggingPushSender;
use App\Jobs\SendPushNotification;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

final class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function register(User $user, string $token, string $app = 'customer', string $language = 'fr')
    {
        return $this->actingAs($user)
            ->withHeader('Accept-Language', $language)
            ->postJson('/api/v1/devices', ['token' => $token, 'platform' => 'android', 'app' => $app]);
    }

    #[Test]
    public function an_install_registers_in_the_language_it_is_showing(): void
    {
        $user = User::factory()->create();

        $this->register($user, 'token-abc', language: 'en')
            ->assertCreated()
            ->assertJsonMissing(['token' => 'token-abc']);

        $this->assertDatabaseHas('device_tokens', ['user_id' => $user->id, 'token' => 'token-abc', 'locale' => 'en']);
    }

    #[Test]
    public function an_account_keeps_at_most_ten_phones_and_tokens_have_a_sane_length(): void
    {
        // Audit NF-059.
        $user = User::factory()->create();

        foreach (range(1, 12) as $n) {
            $this->travel(1)->minutes();
            $this->register($user, "phone-{$n}")->assertCreated();
        }

        $this->assertSame(10, DeviceToken::where('user_id', $user->id)->count());
        $this->assertDatabaseMissing('device_tokens', ['token' => 'phone-1']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'phone-12']);

        $this->register($user, str_repeat('x', 600))->assertStatus(422);
    }

    #[Test]
    public function a_phone_that_changes_hands_stops_notifying_its_previous_owner(): void
    {
        [$first, $second] = User::factory()->count(2)->create();

        $this->register($first, 'shared-phone')->assertCreated();
        $this->register($second, 'shared-phone')->assertCreated();

        $this->assertSame(1, DeviceToken::count());
        $this->assertSame($second->id, DeviceToken::sole()->user_id);
    }

    #[Test]
    public function nobody_can_unregister_someone_elses_phone(): void
    {
        [$owner, $other] = User::factory()->count(2)->create();
        $this->register($owner, 'owners-phone')->assertCreated();

        $this->actingAs($other)->deleteJson('/api/v1/devices', ['token' => 'owners-phone'])->assertNoContent();
        $this->assertSame(1, DeviceToken::count());

        $this->actingAs($owner)->deleteJson('/api/v1/devices', ['token' => 'owners-phone'])->assertNoContent();
        $this->assertSame(0, DeviceToken::count());
    }

    #[Test]
    public function only_a_driver_can_register_the_driver_app(): void
    {
        $this->register(User::factory()->create(), 'not-a-driver', app: 'driver')->assertForbidden();

        $driver = Driver::factory()->create();
        $this->register($driver->user, 'driver-phone', app: 'driver')->assertCreated();
    }

    #[Test]
    public function the_customer_is_notified_when_the_restaurant_accepts(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $customer = Customer::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => Branch::factory()->create()->id,
            'status' => OrderStatus::Placed,
        ]);

        app(OrderStateMachine::class)->transition($order, OrderStatus::Accepted);

        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job): bool => $job->userId === $user->id
            && $job->app === 'customer'
            && $job->title === 'Order accepted'
            && $job->replace['reference'] === $order->reference
            && $job->data['status'] === 'accepted');
    }

    #[Test]
    public function a_change_that_rolls_back_notifies_nobody(): void
    {
        Queue::fake();
        $customer = Customer::factory()->create(['user_id' => User::factory()->create()->id]);
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => Branch::factory()->create()->id,
            'status' => OrderStatus::Placed,
        ]);

        try {
            \DB::transaction(function () use ($order): void {
                app(OrderStateMachine::class)->transition($order, OrderStatus::Accepted);
                throw new RuntimeException('Something later failed.');
            });
        } catch (RuntimeException) {
        }

        Queue::assertNotPushed(SendPushNotification::class);
    }

    #[Test]
    public function each_install_gets_its_own_language_and_dead_tokens_are_forgotten(): void
    {
        // Without Kafka the API sends Firebase pushes itself (DirectPushGateway).
        $user = User::factory()->create();
        DeviceToken::create(['user_id' => $user->id, 'token' => 'french', 'platform' => 'android', 'app' => 'customer', 'locale' => 'fr', 'last_seen_at' => now()]);
        DeviceToken::create(['user_id' => $user->id, 'token' => 'english', 'platform' => 'ios', 'app' => 'customer', 'locale' => 'en', 'last_seen_at' => now()]);
        DeviceToken::create(['user_id' => $user->id, 'token' => 'uninstalled', 'platform' => 'ios', 'app' => 'customer', 'locale' => 'en', 'last_seen_at' => now()]);
        DeviceToken::create(['user_id' => $user->id, 'token' => 'reinstalled', 'install_id' => 'install-kept-1', 'platform' => 'android', 'app' => 'customer', 'locale' => 'en', 'last_seen_at' => now()]);

        $sender = new class implements PushSender
        {
            public array $sent = [];

            public function send(string $token, string $title, string $body, array $data = []): array
            {
                $this->sent[$token] = $body;
                $dead = in_array($token, ['uninstalled', 'reinstalled'], true);

                return ['delivered' => ! $dead, 'simulated' => false, 'unregistered' => $dead, 'provider' => 'fake', 'reference' => null];
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        (new SendPushNotification($user->id, 'customer', 'Order cancelled', 'Order :reference was cancelled.', ['reference' => 'TL-1234']))
            ->handle(new DirectPushGateway($sender, new PushResultHandler));
        // Dead tokens go when their window is judged (PR #50 review 2).
        $this->travel((int) config('push.results.window_seconds') + 1)->seconds();
        $this->artisan('push:settle-results')->assertSuccessful();

        $this->assertSame('La commande TL-1234 a été annulée.', $sender->sent['french']);
        $this->assertSame('Order TL-1234 was cancelled.', $sender->sent['english']);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'uninstalled']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'french']);
        // A phone with an install id stays on record without its dead token.
        $this->assertDatabaseHas('device_tokens', ['install_id' => 'install-kept-1', 'token' => null]);
    }

    #[Test]
    public function without_a_service_account_notifications_are_logged_not_sent(): void
    {
        $this->assertInstanceOf(LoggingPushSender::class, app(PushSender::class));
        $this->assertFalse(app(PushSender::class)->send('t', 'a', 'b')['delivered']);
    }

    #[Test]
    public function fcm_signs_in_as_the_service_account_and_sends_the_message(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $public = openssl_pkey_get_details($key)['key'];

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-token', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/tastylife/messages/0:123']),
        ]);

        $fcm = new FcmPushSender(['project_id' => 'tastylife', 'client_email' => 'push@tastylife.iam', 'private_key' => $pem]);
        $result = $fcm->send('device-token', 'Order accepted', 'Shawar’Mama accepted it.', ['order_id' => 'abc']);

        $this->assertTrue($result['delivered']);
        $this->assertSame('projects/tastylife/messages/0:123', $result['reference']);

        Http::assertSent(function (Request $request) use ($public): bool {
            if (! str_contains($request->url(), 'oauth2')) {
                return false;
            }

            [$header, $claims, $signature] = explode('.', $request['assertion']);
            $decode = fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));

            return openssl_verify("{$header}.{$claims}", $decode($signature), $public, OPENSSL_ALGO_SHA256) === 1
                && json_decode($decode($claims), true)['iss'] === 'push@tastylife.iam';
        });

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://fcm.googleapis.com/v1/projects/tastylife/messages:send'
            && $request->hasHeader('Authorization', 'Bearer google-token')
            && $request['message']['token'] === 'device-token'
            && $request['message']['data'] === ['order_id' => 'abc']);
    }

    #[Test]
    public function fcm_sends_a_delivery_offer_so_the_driver_cannot_miss_it(): void
    {
        // RM-47: Android gets data it builds a ringing, full-screen
        // notification from; iPhones get a time-sensitive alert. Both expire
        // with the offer.
        config(['dispatch.offer_ttl_seconds' => 45]);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-token', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/tastylife/messages/0:124']),
        ]);

        $fcm = new FcmPushSender(['project_id' => 'tastylife', 'client_email' => 'push@tastylife.iam', 'private_key' => $pem]);
        $fcm->send('driver-token', 'New delivery offer', 'A delivery from Burger Lab is waiting for you.', ['type' => 'offer.created', 'delivery_id' => 'd-1']);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'fcm.googleapis.com')) {
                return false;
            }

            $message = $request['message'];

            return ! isset($message['notification'])
                && ! isset($message['android']['notification'])
                && $message['android'] === ['priority' => 'high', 'ttl' => '45s']
                && $message['data'] === [
                    'type' => 'offer.created',
                    'delivery_id' => 'd-1',
                    'title' => 'New delivery offer',
                    'body' => 'A delivery from Burger Lab is waiting for you.',
                    'ttl_seconds' => '45',
                ]
                && $message['apns']['payload']['aps']['interruption-level'] === 'time-sensitive'
                && $message['apns']['payload']['aps']['sound'] === 'default'
                && $message['apns']['payload']['aps']['alert']['title'] === 'New delivery offer'
                && $message['apns']['headers']['apns-push-type'] === 'alert';
        });
    }

    #[Test]
    public function a_delivery_offer_push_expires_with_the_offer(): void
    {
        $user = User::factory()->create();
        DeviceToken::create(['user_id' => $user->id, 'token' => 'driver-phone', 'platform' => 'android', 'app' => 'driver', 'locale' => 'fr', 'last_seen_at' => now()]);

        $gateway = new class implements PushGateway
        {
            /** @var list<array<string, mixed>> */
            public array $published = [];

            public function publish(string $key, array $notification): void
            {
                $this->published[] = $notification;
            }

            public function name(): string
            {
                return 'capture';
            }
        };

        $deadline = now()->addSeconds(45)->startOfSecond();
        $offer = fn (string $expiresAt) => new SendPushNotification(
            $user->id, 'driver', 'New delivery offer', 'A delivery from :restaurant is waiting for you. Answer before it expires.',
            ['restaurant' => 'Burger Lab'], ['type' => 'offer.created', 'delivery_id' => 'd-1'], null, $expiresAt,
        );

        $offer($deadline->toIso8601String())->handle($gateway);

        $this->assertCount(1, $gateway->published);
        $this->assertSame($deadline->utc()->toIso8601ZuluString(), $gateway->published[0]['expires_at']);
        $this->assertSame('Nouvelle offre de livraison', $gateway->published[0]['deliveries'][0]['title']);

        // Still in the queue when the offer ran out: nobody is woken for it.
        $offer(now()->subSecond()->toIso8601String())->handle($gateway);

        $this->assertCount(1, $gateway->published);
    }

    #[Test]
    public function fcm_reports_an_uninstalled_app_instead_of_retrying_it(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-token']),
            'fcm.googleapis.com/*' => Http::response(['error' => [
                'code' => 404,
                'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']],
            ]], 404),
        ]);

        $fcm = new FcmPushSender(['project_id' => 'p', 'client_email' => 'e@x', 'private_key' => $pem]);

        $this->assertTrue($fcm->send('gone', 't', 'b')['unregistered']);
    }
}
