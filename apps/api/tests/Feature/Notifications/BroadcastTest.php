<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Notifications\Broadcasts;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\PushGateway;
use App\Infrastructure\Push\KafkaPushGateway;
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
use Illuminate\Support\Facades\DB;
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

        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message())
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

        $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message())->assertStatus(202);
        $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message())->assertStatus(429);
        // Drivers are counted apart.
        $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message(['audience' => 'drivers']))->assertStatus(202);

        $this->travel(25)->hours();
        $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message())->assertStatus(202);
    }

    #[Test]
    public function a_message_that_would_reach_nobody_or_lacks_a_language_is_refused(): void
    {
        $this->customer(offers: false);

        $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message())->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message(['kind' => 'service', 'title_fr' => '']))->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/api/v1/admin/broadcasts', $this->message(['kind' => 'service', 'body_en' => str_repeat('x', 241)]))->assertStatus(422);
        $this->assertSame(0, Broadcast::count());
    }

    #[Test]
    public function only_administrators_allowed_to_can_send(): void
    {
        $this->customer();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('admin.order.view');

        $this->actingAs($viewer)->postJson('/api/v1/admin/broadcasts', $this->message())->assertForbidden();
        $this->actingAs($viewer)->getJson('/api/v1/admin/broadcasts')->assertForbidden();
        $this->actingAs($viewer)->getJson('/api/v1/admin/broadcasts/preview?audience=customers')->assertForbidden();
        $this->assertSame(0, Broadcast::count());
    }
}
