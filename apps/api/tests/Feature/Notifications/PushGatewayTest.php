<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Devices\PushResultHandler;
use App\Domain\Providers\PushGateway;
use App\Domain\Providers\PushSender;
use App\Infrastructure\Push\DirectPushGateway;
use App\Infrastructure\Push\KafkaPushGateway;
use App\Jobs\SendPushNotification;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The API hands each notification over once, already written in each
 * phone's language, and says which service delivers it: Firebase for
 * iPhones and Android, Huawei Push Kit for Huawei phones.
 */
final class PushGatewayTest extends TestCase
{
    use RefreshDatabase;

    private function capture(): PushGateway
    {
        return new class implements PushGateway
        {
            /** @var list<array{key: string, notification: array<string, mixed>}> */
            public array $published = [];

            public function publish(string $key, array $notification): void
            {
                $this->published[] = ['key' => $key, 'notification' => $notification];
            }

            public function name(): string
            {
                return 'capture';
            }
        };
    }

    private function device(User $user, array $attributes): DeviceToken
    {
        return DeviceToken::create(array_merge([
            'user_id' => $user->id, 'app' => 'customer', 'platform' => 'android', 'locale' => 'en', 'last_seen_at' => now(),
        ], $attributes));
    }

    #[Test]
    public function one_message_carries_every_phone_with_a_token_in_its_own_language(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $ios = $this->device($user, ['install_id' => 'ios-install-1', 'platform' => 'ios', 'token' => 'ios-token', 'push_service' => 'fcm', 'locale' => 'fr']);
        $huawei = $this->device($user, ['install_id' => 'hw-install-1', 'platform' => 'huawei', 'token' => 'hw-token', 'push_service' => 'hms']);
        $this->device($user, ['install_id' => 'no-token-yet', 'platform' => 'android', 'token' => null]);
        $legacyHuawei = $this->device($user, ['platform' => 'huawei', 'token' => 'old-hw-token']);
        $this->device($user, ['install_id' => 'driver-phone', 'app' => 'driver', 'token' => 'driver-token']);

        $gateway = $this->capture();
        (new SendPushNotification($user->id, 'customer', 'Order cancelled', 'Order :reference was cancelled.', ['reference' => 'TL-9'], ['order_id' => 'o-9', 'count' => '2']))
            ->handle($gateway);

        $this->assertCount(1, $gateway->published);
        ['key' => $key, 'notification' => $n] = $gateway->published[0];

        $this->assertSame("user:{$user->id}", $key);
        $this->assertSame(1, $n['schema']);
        $this->assertSame('customer', $n['app']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $n['id']);
        $this->assertSame(now()->utc()->toIso8601ZuluString(), $n['created_at']);
        $this->assertSame(now()->utc()->addHour()->toIso8601ZuluString(), $n['expires_at']);
        $this->assertSame(['order_id' => 'o-9', 'count' => '2'], $n['data']);

        $this->assertSame([
            [$ios->id, 'fcm', 'ios', 'ios-token', 'La commande TL-9 a été annulée.'],
            [$huawei->id, 'hms', 'huawei', 'hw-token', 'Order TL-9 was cancelled.'],
            [$legacyHuawei->id, 'hms', 'huawei', 'old-hw-token', 'Order TL-9 was cancelled.'],
        ], array_map(fn (array $d): array => [$d['device_id'], $d['service'], $d['platform'], $d['token'], $d['body']], $n['deliveries']));
    }

    #[Test]
    public function a_retry_is_the_same_notification(): void
    {
        $user = User::factory()->create();
        $this->device($user, ['token' => 't']);
        $gateway = $this->capture();

        $job = unserialize(serialize(new SendPushNotification($user->id, 'customer', 'Order accepted', 'Order accepted')));
        $job->handle($gateway);
        $job->handle($gateway);

        $this->assertSame($gateway->published[0]['notification']['id'], $gateway->published[1]['notification']['id']);
    }

    #[Test]
    public function nobody_with_a_token_means_nothing_is_published(): void
    {
        $user = User::factory()->create();
        $this->device($user, ['install_id' => 'no-token-yet', 'token' => null]);
        $gateway = $this->capture();

        (new SendPushNotification($user->id, 'customer', 'Order accepted', 'Order accepted'))->handle($gateway);

        $this->assertSame([], $gateway->published);
    }

    #[Test]
    public function without_kafka_the_api_sends_firebase_itself_and_leaves_huawei_to_the_service(): void
    {
        config(['services.kafka.brokers' => []]);
        $this->assertInstanceOf(DirectPushGateway::class, app(PushGateway::class));

        $sender = new class implements PushSender
        {
            public array $tokens = [];

            public function send(string $token, string $title, string $body, array $data = []): array
            {
                $this->tokens[] = $token;

                return ['delivered' => true, 'simulated' => false, 'unregistered' => false, 'provider' => 'fake', 'reference' => null];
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

        (new DirectPushGateway($sender, new PushResultHandler))->publish('user:1', [
            'schema' => 1, 'id' => 'n', 'app' => 'customer', 'created_at' => '', 'expires_at' => '', 'data' => [],
            'deliveries' => [
                ['device_id' => 1, 'service' => 'fcm', 'platform' => 'ios', 'token' => 'a', 'title' => 't', 'body' => 'b'],
                ['device_id' => 2, 'service' => 'hms', 'platform' => 'huawei', 'token' => 'h', 'title' => 't', 'body' => 'b'],
            ],
        ]);

        $this->assertSame(['a'], $sender->tokens);
    }

    #[Test]
    public function direct_sending_retries_only_when_every_phone_failed(): void
    {
        $sender = new class implements PushSender
        {
            public function send(string $token, string $title, string $body, array $data = []): array
            {
                throw new RuntimeException('FCM down');
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'down';
            }
        };

        $this->expectException(RuntimeException::class);

        (new DirectPushGateway($sender, new PushResultHandler))->publish('user:1', [
            'schema' => 1, 'id' => 'n', 'app' => 'customer', 'created_at' => '', 'expires_at' => '', 'data' => [],
            'deliveries' => [['device_id' => 1, 'service' => 'fcm', 'platform' => 'ios', 'token' => 'a', 'title' => 't', 'body' => 'b']],
        ]);
    }

    #[Test]
    public function with_kafka_brokers_set_notifications_go_to_kafka(): void
    {
        config(['services.kafka.brokers' => ['kafka:9092']]);
        app()->forgetInstance(PushGateway::class);

        $this->assertInstanceOf(KafkaPushGateway::class, app(PushGateway::class));
    }

    #[Test]
    public function a_dead_token_reported_by_the_service_is_forgotten_once_and_only_if_unchanged(): void
    {
        $user = User::factory()->create();
        $phone = $this->device($user, ['install_id' => 'install-a', 'token' => 'dead', 'push_service' => 'fcm']);
        $legacy = $this->device($user, ['token' => 'legacy-dead']);
        $renewed = $this->device($user, ['install_id' => 'install-b', 'token' => 'brand-new']);
        $handler = new PushResultHandler;

        $handler->handle(['device_id' => $phone->id, 'token' => 'dead', 'status' => 'unregistered']);
        $handler->handle(['device_id' => $phone->id, 'token' => 'dead', 'status' => 'unregistered']);
        $handler->handle(['device_id' => $legacy->id, 'token' => 'legacy-dead', 'status' => 'unregistered']);
        // Reported against the token the phone had before it registered a new one.
        $handler->handle(['device_id' => $renewed->id, 'token' => 'older-token', 'status' => 'unregistered']);
        $handler->handle(['device_id' => $renewed->id, 'token' => 'brand-new', 'status' => 'delivered']);
        $handler->handle(['nonsense' => true]);

        // Forgotten once the window is judged (PR #50 review 2).
        $this->assertSame('dead', $phone->fresh()->getAttribute('token'));
        $this->travel((int) config('push.results.window_seconds') + 1)->seconds();
        $handler->settle();

        $this->assertNull($phone->fresh()->getAttribute('token'));
        $this->assertNull($phone->fresh()->getAttribute('push_service'));
        $this->assertNull($legacy->fresh());
        $this->assertSame('brand-new', $renewed->fresh()->getAttribute('token'));
    }

    /** @return list<DeviceToken> */
    private function reportDead(PushResultHandler $handler, User $user, int $count, string $prefix): array
    {
        $phones = [];
        for ($i = 0; $i < $count; $i++) {
            $phones[] = $phone = $this->device($user, ['install_id' => "{$prefix}-{$i}", 'token' => "{$prefix}-tok-{$i}", 'push_service' => 'fcm']);
            $handler->handle(['device_id' => $phone->id, 'token' => "{$prefix}-tok-{$i}", 'service' => 'fcm', 'status' => 'unregistered']);
        }

        return $phones;
    }

    private function delivered(PushResultHandler $handler, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $handler->handle(['device_id' => 999999, 'token' => 'x', 'service' => 'fcm', 'status' => 'delivered']);
        }
    }

    private function nextWindow(): void
    {
        $this->travel((int) config('push.results.window_seconds'))->seconds();
    }

    /** @param  list<DeviceToken>  $phones */
    private function stillHaveTokens(array $phones): int
    {
        return collect($phones)->filter(fn (DeviceToken $p): bool => $p->fresh()?->getAttribute('token') !== null)->count();
    }

    #[Test]
    public function review_f9_a_broken_sender_loses_no_token_in_any_window(): void
    {
        Log::spy();
        $user = User::factory()->create();
        $handler = new PushResultHandler;
        $phones = [];

        // A wrong Firebase project for three windows: every send comes back
        // unregistered. Before, the first ~19 of each window were wiped.
        for ($w = 0; $w < 3; $w++) {
            $phones = [...$phones, ...$this->reportDead($handler, $user, 30, "w{$w}")];
            $this->nextWindow();
            $handler->settle();
        }

        $this->assertSame(90, $this->stillHaveTokens($phones));
        $this->assertTrue(PushResultHandler::suspect('fcm'));
        Log::shouldHaveReceived('critical')->times(3);
    }

    #[Test]
    public function review_f9_the_sender_stays_suspect_through_quiet_windows_until_it_delivers_again(): void
    {
        $user = User::factory()->create();
        $handler = new PushResultHandler;

        $this->reportDead($handler, $user, 30, 'broken');
        $this->nextWindow();
        $handler->settle();

        // A quiet window: five reports are too few to judge, and the sender
        // is still suspect, so they are kept.
        $quiet = $this->reportDead($handler, $user, 5, 'quiet');
        $this->nextWindow();
        $handler->settle();
        $this->assertSame(5, $this->stillHaveTokens($quiet));

        // Fixed: phones receive again; the dead ones reported now go.
        $this->delivered($handler, 25);
        $dead = $this->reportDead($handler, $user, 5, 'after');
        $this->nextWindow();
        $handler->settle();

        $this->assertSame(0, $this->stillHaveTokens($dead));
        $this->assertFalse(PushResultHandler::suspect('fcm'));
    }

    #[Test]
    public function nf154_a_sender_that_breaks_in_a_quiet_spell_loses_no_token(): void
    {
        $user = User::factory()->create();
        $handler = new PushResultHandler;

        // No busy window has ever been judged: a few sends, all unregistered.
        $quiet = $this->reportDead($handler, $user, 5, 'quiet');
        $this->nextWindow();
        $handler->settle();

        $this->assertSame(5, $this->stillHaveTokens($quiet));
        // Too little to raise the alarm on.
        $this->assertFalse(PushResultHandler::suspect('fcm'));
    }

    #[Test]
    public function nf154_after_a_healthy_busy_window_a_quiet_window_is_cleaned_as_usual(): void
    {
        $user = User::factory()->create();
        $handler = new PushResultHandler;

        $this->delivered($handler, 25);
        $this->nextWindow();
        $handler->settle();

        $quiet = $this->reportDead($handler, $user, 3, 'quiet');
        $this->nextWindow();
        $handler->settle();

        $this->assertSame(0, $this->stillHaveTokens($quiet));
    }

    #[Test]
    public function review_f9_a_working_sender_with_mostly_dead_tokens_is_still_cleaned(): void
    {
        $user = User::factory()->create();
        $handler = new PushResultHandler;

        // A send to an old install base: most tokens are dead, a few phones
        // still receive. That is a healthy sender with stale tokens.
        $this->delivered($handler, 3);
        $dead = $this->reportDead($handler, $user, 40, 'stale');
        $this->nextWindow();
        $handler->settle();

        $this->assertSame(0, $this->stillHaveTokens($dead));
        $this->assertFalse(PushResultHandler::suspect('fcm'));
    }

    #[Test]
    public function review_f9_a_phone_that_registered_a_new_token_before_judging_keeps_it(): void
    {
        $user = User::factory()->create();
        $handler = new PushResultHandler;
        [$phone] = $this->reportDead($handler, $user, 1, 'renewed');

        $phone->forceFill(['token' => 'fresh-token'])->save();
        $this->nextWindow();
        $handler->settle();

        $this->assertSame('fresh-token', $phone->fresh()->getAttribute('token'));
        $this->assertNull($phone->fresh()->getAttribute('unregistered_at'));
    }

    #[Test]
    public function review_f9_the_thresholds_come_from_config_push(): void
    {
        $this->assertSame(600, config('push.results.window_seconds'));
        $this->assertSame(20, config('push.results.min_results'));
        $this->assertSame(0.02, config('push.results.suspect_delivered_share'));
    }
}
