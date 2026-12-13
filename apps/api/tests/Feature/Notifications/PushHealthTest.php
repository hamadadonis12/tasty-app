<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Devices\PushHealth;
use App\Application\Devices\PushMonitor;
use App\Application\Devices\PushReasons;
use App\Application\Devices\PushResultHandler;
use App\Domain\Accounts\AdminRole;
use App\Domain\Providers\PushGateway;
use App\Domain\Providers\PushSender;
use App\Infrastructure\Push\DirectPushGateway;
use App\Infrastructure\Push\FcmPushSender;
use App\Infrastructure\Push\LoggingPushSender;
use App\Jobs\SendPushNotification;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The owner's staging report (13 Dec 2026): admin showed "4 of 4 people ·
 * 0 phones" and no push arrived, with nothing saying why. These hold the
 * API to telling plainly what happened to pushes, and to the admin Push
 * health page.
 */
final class PushHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function phone(User $user, string $app = 'customer', ?string $token = 'tok', string $platform = 'android'): DeviceToken
    {
        return DeviceToken::create([
            'user_id' => $user->id, 'app' => $app, 'platform' => $platform,
            'token' => $token === null ? null : $token.'-'.Str::random(6),
            'push_service' => $token === null ? null : 'fcm',
            'locale' => 'en', 'last_seen_at' => now(), 'install_id' => (string) Str::uuid(),
        ]);
    }

    private function statusMessage(array $over = []): array
    {
        return array_replace_recursive([
            'schema' => 1, 'kind' => 'status', 'instance' => 'push-1',
            'started_at' => now()->subHour()->toIso8601String(), 'at' => now()->toIso8601String(), 'reading' => true,
            'providers' => ['fcm' => ['configured' => true, 'project_id' => 'tastylife-staging'], 'hms' => ['configured' => false],
                'apns' => ['configured' => false, 'environment' => 'production'], 'apns_voip' => ['configured' => false]],
            'counts' => ['notifications' => 3, 'delivered' => 3, 'failed' => 0, 'unregistered' => 0, 'expired' => 0],
            'last_notification_at' => now()->toIso8601String(), 'last_failure' => null,
        ], $over);
    }

    #[Test]
    public function every_result_is_kept_with_a_plain_reason_and_without_the_token(): void
    {
        $user = User::factory()->create();
        $device = $this->phone($user, platform: 'ios');

        $handler = new PushResultHandler;
        foreach ([
            ['failed', 'apns_auth_error: Apple refused Firebase (HTTP 401 THIRD_PARTY_AUTH_ERROR)'],
            ['failed', 'not_configured: FCM_CREDENTIALS is not set on the push service'],
            ['unregistered', 'HTTP 404 UNREGISTERED'],
            ['delivered', null],
        ] as [$status, $error]) {
            $handler->handle(['notification_id' => 'n-1', 'device_id' => $device->id, 'token' => (string) $device->token, 'service' => 'fcm', 'status' => $status, 'error' => $error, 'attempts' => 1]);
        }

        $recent = app(PushMonitor::class)->recent();
        $this->assertSame([null, PushReasons::TOKEN_INVALID, PushReasons::NOT_CONFIGURED, PushReasons::APPLE_KEY_MISSING], array_column($recent, 'reason'));
        $this->assertSame(['customer', 'ios'], [$recent[0]['app'], $recent[0]['platform']]);
        $this->assertStringNotContainsString((string) $device->token, json_encode($recent));
        $this->assertDatabaseMissing('push_results', ['error' => (string) $device->token]);
    }

    #[Test]
    public function the_reasons_read_firebase_huawei_and_apple_errors(): void
    {
        $this->assertSame(PushReasons::WRONG_PROJECT, PushReasons::of('failed', 'sender_id_mismatch: check FCM_CREDENTIALS (HTTP 403 SENDER_ID_MISMATCH)'));
        $this->assertSame(PushReasons::NOT_ALLOWED, PushReasons::of('failed', 'HTTP 403 PERMISSION_DENIED'));
        $this->assertSame(PushReasons::SIGN_IN_FAILED, PushReasons::of('failed', 'Google sign-in: HTTP 400'));
        $this->assertSame(PushReasons::PROVIDER_UNAVAILABLE, PushReasons::of('failed', 'HTTP 503 UNAVAILABLE'));
        $this->assertSame(PushReasons::APPLE_SETUP, PushReasons::of('failed', 'HTTP 400 DeviceTokenNotForTopic'));
        $this->assertSame(PushReasons::EXPIRED, PushReasons::of('expired', 'Expired before it could be sent.'));
        $this->assertSame(PushReasons::OTHER, PushReasons::of('failed', 'Something new'));
    }

    #[Test]
    public function without_kafka_and_without_firebase_keys_each_phone_is_reported_not_sent(): void
    {
        $user = User::factory()->create();
        $android = $this->phone($user);
        $huawei = $this->phone($user, platform: 'huawei');
        $huawei->forceFill(['push_service' => 'hms'])->save();

        (new DirectPushGateway(new LoggingPushSender, new PushResultHandler))->publish('user:1', [
            'schema' => 1, 'id' => 'n-direct', 'app' => 'customer', 'created_at' => now()->toIso8601ZuluString(), 'expires_at' => now()->addHour()->toIso8601ZuluString(),
            'data' => ['type' => 'order.changed'],
            'deliveries' => [
                ['device_id' => $android->id, 'service' => 'fcm', 'platform' => 'android', 'token' => (string) $android->token, 'title' => 't', 'body' => 'b'],
                ['device_id' => $huawei->id, 'service' => 'hms', 'platform' => 'huawei', 'token' => (string) $huawei->token, 'title' => 't', 'body' => 'b'],
            ],
        ]);

        $reasons = array_column(app(PushMonitor::class)->recent(10, 'n-direct'), 'reason');
        sort($reasons);
        $this->assertSame([PushReasons::NEEDS_PUSH_SERVICE, PushReasons::NOT_CONFIGURED], $reasons);
    }

    #[Test]
    public function a_bare_404_from_firebase_is_not_a_dead_token_and_apples_refusal_is_named(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $fcm = new FcmPushSender(['project_id' => 'deleted-project', 'client_email' => 'e@x', 'private_key' => $pem]);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-token']),
            'fcm.googleapis.com/*' => Http::sequence()
                ->push(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.']], 404)
                ->push(['error' => ['code' => 401, 'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'THIRD_PARTY_AUTH_ERROR']]]], 401),
        ]);

        try {
            $fcm->send('kept', 't', 'b');
            $this->fail('A wrong project must not pass as a dead token.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HTTP 404', $e->getMessage());
        }

        try {
            $fcm->send('kept', 't', 'b');
            $this->fail('Apple refusing Firebase must be a failure.');
        } catch (RuntimeException $e) {
            $this->assertSame(PushReasons::APPLE_KEY_MISSING, PushReasons::of('failed', $e->getMessage()));
        }
    }

    #[Test]
    public function a_push_that_could_not_be_handed_over_is_counted_logged_and_shown(): void
    {
        $user = User::factory()->create();
        $job = new SendPushNotification($user->id, 'customer', 'Order accepted', ':restaurant has accepted order :reference.');
        $job->failed(new RuntimeException('Kafka is unavailable (circuit open).'));

        $failures = app(PushMonitor::class)->handoverFailures();
        $this->assertSame(1, $failures['last_hour']);
        $this->assertSame('Kafka is unavailable (circuit open).', $failures['last']['error'] ?? null);
        $this->assertContains('handover_failing', app(PushHealth::class)->problems());
    }

    #[Test]
    public function the_page_says_when_the_push_service_is_silent_or_has_no_firebase_key(): void
    {
        config(['services.kafka.brokers' => ['kafka:9092']]);
        $health = fn () => app(PushHealth::class)->report();

        $this->assertContains('service_never_heard', $health()['problems']);

        app(PushMonitor::class)->recordStatus($this->statusMessage(['providers' => ['fcm' => ['configured' => false, 'project_id' => null]]]));
        $report = $health();
        $this->assertContains('fcm_missing', $report['problems']);
        $this->assertFalse($report['service']['silent']);
        $this->assertTrue($report['service']['reading']);

        $this->travel(10)->minutes();
        $this->assertContains('service_silent', $health()['problems']);
    }

    #[Test]
    public function the_page_counts_phones_with_a_working_token_per_app_and_system(): void
    {
        $user = User::factory()->create();
        $this->phone($user);
        $this->phone($user, token: null);
        $this->phone(User::factory()->create(), platform: 'ios');
        $this->phone(User::factory()->create(), 'driver', platform: 'android')->forceFill(['unregistered_at' => now(), 'unregistered_service' => 'fcm'])->save();

        $phones = collect(app(PushHealth::class)->report()['phones'])->keyBy(fn (array $p): string => $p['app'].'/'.$p['platform']);

        $this->assertSame(['phones' => 2, 'with_token' => 1, 'without_token' => 1], array_intersect_key($phones['customer/android'], array_flip(['phones', 'with_token', 'without_token'])));
        $this->assertSame(1, $phones['customer/ios']['with_token']);
        // A token reported dead and waiting to be forgotten does not count as working.
        $this->assertSame(0, $phones['driver/android']['with_token']);
    }

    #[Test]
    public function only_a_super_admin_opens_push_health_and_no_secret_is_shown(): void
    {
        config(['services.kafka.brokers' => ['kafka:9092']]);
        app(PushMonitor::class)->recordStatus($this->statusMessage());

        $this->actingAs(User::factory()->adminWith(AdminRole::Marketing)->create())
            ->getJson('/api/v1/admin/push-health')->assertForbidden();

        $response = $this->actingAs(User::factory()->admin()->create())->getJson('/api/v1/admin/push-health')->assertOk();
        $response->assertJsonPath('data.service.providers.fcm.project_id', 'tastylife-staging')
            ->assertJsonPath('data.kafka', true);
        $this->assertStringNotContainsString('private_key', $response->getContent());
    }

    #[Test]
    public function a_test_notification_goes_to_one_persons_phones_found_by_phone_number(): void
    {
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
        $this->app->instance(PushGateway::class, $gateway);

        $driver = User::factory()->driver()->create(['phone' => '+243810000111']);
        $this->phone($driver, 'driver');
        $this->phone($driver, 'customer');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson('/api/v1/admin/push-health/test', ['app' => 'driver', 'phone' => '+243810000111'])
            ->assertCreated()
            ->assertJsonPath('data.phones', 1)
            ->assertJsonPath('data.handed_over', true);

        $this->assertCount(1, $gateway->published);
        $this->assertSame('driver', $gateway->published[0]['app']);
        $this->assertSame('push.test', $gateway->published[0]['data']['type']);
        $this->assertSame('Test notification', $gateway->published[0]['deliveries'][0]['title']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'push.test_sent']);
        // Not kept in the person's inbox.
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $driver->id]);
    }

    #[Test]
    public function a_test_notification_says_plainly_when_it_cannot_be_sent(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create(['phone' => '+243810000222']);
        $this->phone($customer, token: null);

        $this->actingAs($admin)->postJson('/api/v1/admin/push-health/test', ['app' => 'customer', 'phone' => '+243810000222'])
            ->assertUnprocessable()
            ->assertJsonFragment(['This person has the app but no phone with a push token. On the phone, allow notifications for the app and open it again.']);

        $this->actingAs($admin)->postJson('/api/v1/admin/push-health/test', ['app' => 'customer', 'phone' => '+243810000999'])
            ->assertUnprocessable();

        // Kafka down: the page is told at once, and the failure is counted.
        $this->phone($customer);
        $this->app->instance(PushGateway::class, new class implements PushGateway
        {
            public function publish(string $key, array $notification): void
            {
                throw new RuntimeException('Kafka is unavailable.');
            }

            public function name(): string
            {
                return 'down';
            }
        });

        $this->actingAs($admin)->postJson('/api/v1/admin/push-health/test', ['app' => 'customer', 'phone' => '+243810000222'])
            ->assertCreated()
            ->assertJsonPath('data.handed_over', false)
            ->assertJsonPath('data.reason', PushReasons::HANDOVER_FAILED);
        $this->assertSame(1, app(PushMonitor::class)->handoverFailures()['last_hour']);
    }

    #[Test]
    public function the_api_without_kafka_or_firebase_says_so(): void
    {
        config(['services.kafka.brokers' => []]);
        $this->assertInstanceOf(LoggingPushSender::class, app(PushSender::class));

        $problems = app(PushHealth::class)->problems();

        $this->assertContains('push_service_off', $problems);
        $this->assertContains('api_fcm_missing', $problems);
        $this->assertContains('no_tokens', $problems);
        Cache::flush();
    }

    #[Test]
    public function the_on_call_alert_names_a_silent_push_service_and_a_missing_firebase_key(): void
    {
        config(['services.kafka.brokers' => ['kafka:9092']]);

        $this->artisan('ops:monitor')->expectsOutputToContain('The push service has never reported')->assertSuccessful();

        app(PushMonitor::class)->recordStatus($this->statusMessage(['providers' => ['fcm' => ['configured' => false, 'project_id' => null]]]));
        $this->artisan('ops:monitor')->expectsOutputToContain('The push service has no Firebase key (FCM_CREDENTIALS)')->assertSuccessful();
    }

    #[Test]
    public function the_page_says_when_the_push_switch_is_off(): void
    {
        $this->assertNotContains('switched_off', app(PushHealth::class)->problems());

        DB::table('feature_overrides')->insert(['name' => 'push-notifications', 'state' => 'off', 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();

        $this->assertContains('switched_off', app(PushHealth::class)->problems());
    }
}
