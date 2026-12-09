<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Notifications\Broadcasts;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\PushGateway;
use App\Infrastructure\Push\KafkaPushGateway;
use App\Jobs\SendBroadcastBatch;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Broadcast;
use App\Models\City;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\JsonSchema;
use Tests\TestCase;

/**
 * Messages to many customers or drivers (tracker G-127, #51).
 */
final class BroadcastTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var PushGateway&object{published: list<array{key: string, notification: array<string, mixed>}>, fail: bool} */
    private PushGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();
        $this->gateway = new class implements PushGateway
        {
            /** @var list<array{key: string, notification: array<string, mixed>}> */
            public array $published = [];

            public bool $fail = false;

            public function publish(string $key, array $notification): void
            {
                if ($this->fail) {
                    throw new RuntimeException('Kafka is down.');
                }
                $this->published[] = ['key' => $key, 'notification' => $notification];
            }

            public function name(): string
            {
                return 'capture';
            }
        };
        $this->app->instance(PushGateway::class, $this->gateway);
    }

    private function customer(bool $offers = true, ?string $phoneLanguage = 'fr'): Customer
    {
        $customer = Customer::factory()->create(['user_id' => User::factory()->create()->id, 'notify_offers' => $offers]);

        if ($phoneLanguage !== null) {
            DeviceToken::create([
                'user_id' => $customer->user_id, 'app' => 'customer', 'platform' => 'android', 'token' => 'tok-'.Str::random(8),
                'locale' => $phoneLanguage, 'last_seen_at' => now(), 'install_id' => (string) Str::uuid(),
            ]);
        }

        return $customer;
    }

    private function send(array $message)
    {
        return $this->actingAs($this->admin)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/broadcasts', $message);
    }

    private function message(array $overrides = []): array
    {
        return $overrides + [
            'audience' => 'customers',
            'kind' => 'offers',
            'title_en' => 'Free delivery today',
            'body_en' => 'Every order delivered free until midnight.',
            'title_fr' => 'Livraison gratuite aujourd’hui',
            'body_fr' => 'Toutes les commandes livrées gratuitement jusqu’à minuit.',
        ];
    }

    #[Test]
    public function the_preview_counts_only_people_who_can_receive_it(): void
    {
        $this->customer(offers: true);
        $this->customer(offers: true, phoneLanguage: null);
        $this->customer(offers: false);
        $suspended = $this->customer(offers: true);
        $suspended->user->suspend('Fraud', $this->admin);
        Customer::factory()->create(['user_id' => null, 'notify_offers' => true]);

        $this->actingAs($this->admin)->getJson('/api/v1/admin/broadcasts/preview?audience=customers&kind=offers')
            ->assertOk()->assertJsonPath('data.people', 2)->assertJsonPath('data.with_app', 1);

        // News about the service itself goes to everyone, offers or not.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/broadcasts/preview?audience=customers&kind=service')
            ->assertOk()->assertJsonPath('data.people', 3);

        Driver::factory()->approved()->create();
        Driver::factory()->create();
        Driver::factory()->suspendedKyc()->create();
        // Drivers only ever get service messages.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/broadcasts/preview?audience=drivers&kind=offers')
            ->assertOk()->assertJsonPath('data.people', 2)->assertJsonPath('data.kind', 'service');
    }

    #[Test]
    public function customers_in_a_city_are_those_who_ordered_there_lately(): void
    {
        $city = City::create([
            'public_id' => (string) Str::uuid(), 'code' => 'goma', 'name' => 'Goma', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF', 'active' => true, 'is_default' => false,
        ]);
        $branch = Branch::factory()->create(['city_id' => $city->id]);
        $recent = $this->customer();
        $long = $this->customer();
        $this->customer();
        Order::factory()->create(['branch_id' => $branch->id, 'customer_id' => $recent->id, 'status' => OrderStatus::Delivered]);
        Order::factory()->create(['branch_id' => $branch->id, 'customer_id' => $long->id, 'created_at' => now()->subYear()]);

        $this->actingAs($this->admin)->getJson("/api/v1/admin/broadcasts/preview?audience=customers&city_id={$city->public_id}")
            ->assertOk()->assertJsonPath('data.people', 1);
    }

    #[Test]
    public function a_message_reaches_every_inbox_and_phone_in_batches_in_each_phones_language(): void
    {
        config(['broadcasts.batch_size' => 2]);
        $french = $this->customer(phoneLanguage: 'fr');
        $english = $this->customer(phoneLanguage: 'en');
        $lingala = $this->customer(phoneLanguage: 'ln');
        $noPhone = $this->customer(phoneLanguage: null);
        $this->customer(offers: false);

        $id = $this->send($this->message())
            ->assertStatus(202)
            ->assertJsonPath('data.expected_recipients', 4)
            ->json('data.id');

        $broadcast = Broadcast::where('public_id', $id)->sole();
        $this->assertSame('sent', $broadcast->status);
        $this->assertSame(4, $broadcast->recipients);
        $this->assertSame(3, $broadcast->phones);
        $this->assertSame(2, $broadcast->batches_done);
        $this->assertNotNull($broadcast->finished_at);

        // In every inbox, once.
        $this->assertSame(4, DB::table('user_notifications')->where('broadcast_id', $broadcast->id)->count());
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $noPhone->user_id)->count());

        $titles = [];
        foreach ($this->gateway->published as $p) {
            $titles[$p['key']] = $p['notification']['deliveries'][0]['title'];
            $this->assertSame([], JsonSchema::events()->errors('push.notification.v1.schema.json', json_decode(KafkaPushGateway::encode($p['notification']))));
            $this->assertSame(['type' => 'broadcast', 'broadcast_id' => $id], $p['notification']['data']);
        }
        $this->assertSame([
            "user:{$french->user_id}" => 'Livraison gratuite aujourd’hui',
            "user:{$english->user_id}" => 'Free delivery today',
            // Lingala reads French, as everywhere else (TranslationTest).
            "user:{$lingala->user_id}" => 'Livraison gratuite aujourd’hui',
        ], $titles);

        $audit = AuditLog::where('action', 'broadcast.sent')->sole();
        $this->assertSame(4, $audit->after['people']);

        // The inbox shows it in the reader's language.
        $this->forgetAuthenticatedUser();
        $this->actingAs($english->user)->withHeader('Accept-Language', 'en')->getJson('/api/v1/customer/notifications')
            ->assertOk()->assertJsonPath('data.0.title', 'Free delivery today')->assertJsonPath('data.0.type', 'broadcast');
        $this->forgetAuthenticatedUser();
        $this->actingAs($english->user)->withHeader('Accept-Language', 'fr')->getJson('/api/v1/customer/notifications')
            ->assertOk()->assertJsonPath('data.0.body', 'Toutes les commandes livrées gratuitement jusqu’à minuit.');

        // And the history says how far it went.
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/broadcasts')
            ->assertOk()->assertJsonPath('data.0.status', 'sent')->assertJsonPath('data.0.recipients', 4)->assertJsonPath('data.0.phones', 3);
    }

    #[Test]
    public function a_batch_that_fails_is_retried_without_a_second_inbox_entry(): void
    {
        $this->customer();
        $this->customer();
        $broadcast = Broadcast::create($this->message() + ['status' => 'queued', 'expected_recipients' => 2]);
        $broadcasts = app(Broadcasts::class);

        $this->gateway->fail = true;
        try {
            $broadcasts->sendBatch($broadcast, $this->gateway);
            $this->fail('A gateway that refuses everyone must fail the batch.');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, $broadcast->fresh()->cursor_user_id);

        $this->gateway->fail = false;
        $broadcasts->sendBatch($broadcast->fresh(), $this->gateway);

        $this->assertSame(2, DB::table('user_notifications')->where('broadcast_id', $broadcast->id)->count());
        $this->assertSame('sent', $broadcast->fresh()->status);
        $this->assertCount(2, $this->gateway->published);
    }

    #[Test]
    public function only_a_few_messages_a_day_reach_one_audience(): void
    {
        config(['broadcasts.daily_limit' => 1]);
        $this->customer();
        Driver::factory()->approved()->create();

        $this->send($this->message())->assertStatus(202);
        $this->send($this->message())->assertStatus(429);
        // Drivers are counted apart.
        $this->send($this->message(['audience' => 'drivers']))->assertStatus(202);

        $this->travel(25)->hours();
        $this->send($this->message())->assertStatus(202);
    }

    #[Test]
    public function a_message_that_would_reach_nobody_or_lacks_a_language_is_refused(): void
    {
        $this->customer(offers: false);

        $this->send($this->message())->assertStatus(422);
        $this->send($this->message(['kind' => 'service', 'title_fr' => '']))->assertStatus(422);
        $this->send($this->message(['kind' => 'service', 'body_en' => str_repeat('x', 241)]))->assertStatus(422);
        $this->assertSame(0, Broadcast::count());
    }

    #[Test]
    public function only_administrators_allowed_to_can_send(): void
    {
        $this->customer();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('admin.order.view');

        $this->actingAs($viewer)->withHeader('Idempotency-Key', 'k-viewer')->postJson('/api/v1/admin/broadcasts', $this->message())->assertForbidden();
        $this->actingAs($viewer)->getJson('/api/v1/admin/broadcasts')->assertForbidden();
        $this->actingAs($viewer)->getJson('/api/v1/admin/broadcasts/preview?audience=customers')->assertForbidden();
        $this->assertSame(0, Broadcast::count());
    }

    #[Test]
    public function sending_needs_a_retry_key_so_a_resent_request_cannot_send_twice(): void
    {
        // Review M2.
        $this->customer();

        $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message())->assertStatus(422);

        $twice = fn () => $this->actingAs($this->admin)->withHeader('Idempotency-Key', 'same-send')
            ->postJson('/api/v1/admin/broadcasts', $this->message());
        $twice()->assertStatus(202);
        $twice()->assertStatus(202);

        $this->assertSame(1, Broadcast::count());
    }

    #[Test]
    public function waiting_for_another_batch_never_uses_up_the_message(): void
    {
        // Review M1: a lock left by a killed worker only delays the batch.
        $this->customer();
        $broadcast = Broadcast::create($this->message() + ['status' => 'sending', 'expected_recipients' => 1]);
        Cache::lock(SendBroadcastBatch::lockName($broadcast->id), 60)->get();

        $job = (new SendBroadcastBatch($broadcast->id))->withFakeQueueInteractions();
        $job->handle(app(Broadcasts::class), $this->gateway);

        $job->assertReleased(10);
        $job->assertNotFailed();
        $this->assertFalse(property_exists($job, 'tries'), 'Retried until a deadline, not a number of tries.');
        $this->assertGreaterThan(now()->addHour(), $job->retryUntil());
        $this->assertLessThan((int) config('queue.connections.redis.retry_after'), $job->timeout);
        $this->assertSame('sending', $broadcast->fresh()->status);
        $this->assertSame(0, DB::table('user_notifications')->count());
    }

    #[Test]
    public function a_batch_cut_short_carries_on_from_the_last_person_reached(): void
    {
        config(['broadcasts.batch_size' => 1]);
        $first = $this->customer();
        $second = $this->customer();
        $third = $this->customer();
        $broadcast = Broadcast::create($this->message() + ['status' => 'queued', 'expected_recipients' => 3]);

        // The first batch ran, then the worker died before the next was queued.
        app(Broadcasts::class)->sendBatch($broadcast, $this->gateway);
        $this->assertSame($first->user_id, $broadcast->fresh()->cursor_user_id);

        (new SendBroadcastBatch($broadcast->id))->handle(app(Broadcasts::class), $this->gateway);

        $fresh = $broadcast->fresh();
        $this->assertSame('sent', $fresh->status);
        $this->assertSame(3, $fresh->recipients);
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $first->user_id)->count());
        $this->assertSame(
            ["user:{$first->user_id}", "user:{$second->user_id}", "user:{$third->user_id}"],
            array_column($this->gateway->published, 'key'),
            'Each person once.',
        );
    }

    #[Test]
    public function a_failed_message_can_be_resumed_and_reaches_only_those_it_missed(): void
    {
        $first = $this->customer();
        $second = $this->customer();
        $broadcast = Broadcast::create($this->message() + [
            'status' => 'failed', 'expected_recipients' => 2, 'recipients' => 1, 'cursor_user_id' => $first->user_id, 'finished_at' => now(),
        ]);
        DB::table('user_notifications')->insert([
            'public_id' => (string) Str::uuid(), 'user_id' => $first->user_id, 'broadcast_id' => $broadcast->id, 'type' => 'broadcast',
            'title_key' => 't', 'body_key' => 'b', 'created_at' => now(),
        ]);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/broadcasts/{$broadcast->public_id}/resume")->assertStatus(422);
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', 'resume-1')
            ->postJson("/api/v1/admin/broadcasts/{$broadcast->public_id}/resume")
            ->assertStatus(202);

        $fresh = $broadcast->fresh();
        $this->assertSame('sent', $fresh->status);
        $this->assertSame(2, $fresh->recipients);
        $this->assertSame(["user:{$second->user_id}"], array_column($this->gateway->published, 'key'));
        $this->assertSame(1, AuditLog::where('action', 'broadcast.resumed')->count());

        // Nothing left to resume.
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', 'resume-2')
            ->postJson("/api/v1/admin/broadcasts/{$broadcast->public_id}/resume")
            ->assertStatus(409);
    }

    #[Test]
    public function a_message_still_making_progress_cannot_be_resumed_until_it_stalls(): void
    {
        // PR #60 review, NF-165: "stalled" is no progress for a while, not
        // "started long ago", and is decided by the API.
        config(['broadcasts.stalled_after_minutes' => 10]);
        $this->customer();
        $broadcast = Broadcast::create($this->message() + [
            'status' => 'sending', 'expected_recipients' => 1, 'started_at' => now()->subHours(2), 'progress_at' => now()->subMinutes(2),
        ]);

        $this->actingAs($this->admin)->getJson('/api/v1/admin/broadcasts')
            ->assertOk()->assertJsonPath('data.0.stalled', false);
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', 'resume-early')
            ->postJson("/api/v1/admin/broadcasts/{$broadcast->public_id}/resume")
            ->assertStatus(409)->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');
        $this->assertSame(0, $broadcast->fresh()->generation);
        $this->assertSame([], $this->gateway->published);

        $this->travel(9)->minutes();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/broadcasts')
            ->assertOk()->assertJsonPath('data.0.stalled', true);
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', 'resume-stalled')
            ->postJson("/api/v1/admin/broadcasts/{$broadcast->public_id}/resume")
            ->assertStatus(202);

        $this->assertSame(1, $broadcast->fresh()->generation);
        $this->assertSame('sent', $broadcast->fresh()->status);
        $audit = AuditLog::where('action', 'broadcast.resumed')->sole();
        $this->assertSame(1, $audit->after['generation']);
        $this->assertSame('sending', $audit->before['status']);
    }

    #[Test]
    public function a_resumed_message_is_not_resumed_twice_in_a_row(): void
    {
        $this->customer();
        $broadcast = Broadcast::create($this->message() + ['status' => 'failed', 'expected_recipients' => 1]);
        // Its batches are queued, not run, so it is still going out.
        Queue::fake();

        $resume = fn (string $key) => $this->actingAs($this->admin)->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/admin/broadcasts/{$broadcast->public_id}/resume");
        $resume('resume-a')->assertStatus(202);
        $resume('resume-b')->assertStatus(409);

        Queue::assertPushed(SendBroadcastBatch::class, 1);
        Queue::assertPushed(SendBroadcastBatch::class, fn (SendBroadcastBatch $job) => $job->generation === 1);
    }

    #[Test]
    public function an_old_chain_stops_and_its_failure_does_not_fail_the_resumed_message(): void
    {
        $this->customer();
        // Resumed once: the live chain is generation 1.
        $broadcast = Broadcast::create($this->message() + ['status' => 'sending', 'expected_recipients' => 1, 'generation' => 1, 'progress_at' => now()]);

        $old = (new SendBroadcastBatch($broadcast->id, 0))->withFakeQueueInteractions();
        $old->handle(app(Broadcasts::class), $this->gateway);
        $this->assertSame([], $this->gateway->published, 'The old chain sends nothing more.');
        $old->assertNotReleased();

        $old->failed(new RuntimeException('Kafka is down.'));
        $this->assertSame('sending', $broadcast->fresh()->status);

        (new SendBroadcastBatch($broadcast->id, 1))->failed(new RuntimeException('Kafka is down.'));
        $this->assertSame('failed', $broadcast->fresh()->status);
    }

    #[Test]
    public function a_batch_cut_short_after_its_pushes_does_not_push_them_again(): void
    {
        // PR #60 review, NF-165: the cursor is saved after the pushes, so a
        // crash in between sends the batch again; its people are not pushed
        // to a second time.
        $first = $this->customer();
        $second = $this->customer();
        $broadcast = Broadcast::create($this->message() + ['status' => 'queued', 'expected_recipients' => 2]);
        $broadcasts = app(Broadcasts::class);

        $broadcasts->sendBatch($broadcast, $this->gateway);
        $this->assertCount(2, $this->gateway->published);
        $this->assertSame(2, DB::table('user_notifications')->where('broadcast_id', $broadcast->id)->whereNotNull('pushed_at')->count());

        // The worker died before the cursor was saved.
        $broadcast->forceFill(['status' => 'sending', 'cursor_user_id' => 0, 'recipients' => 0, 'phones' => 0, 'finished_at' => null])->save();
        $broadcasts->sendBatch($broadcast->fresh(), $this->gateway);

        $this->assertSame(["user:{$first->user_id}", "user:{$second->user_id}"], array_column($this->gateway->published, 'key'));
        $this->assertSame(2, DB::table('user_notifications')->where('broadcast_id', $broadcast->id)->count());
        $this->assertSame('sent', $broadcast->fresh()->status);
    }
}
