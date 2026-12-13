<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Devices\PushResultHandler;
use App\Application\Notifications\CampaignDelivery;
use App\Application\Notifications\Campaigns;
use App\Application\Privacy\Consents;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\PushGateway;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\MarketingCampaign;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Marketing segments and campaigns (close-out: marketing and push).
 */
final class MarketingCampaignTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var PushGateway&object{published: list<array{key: string, notification: array<string, mixed>}>} */
    private PushGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();
        // Midday in Kinshasa: outside quiet hours.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 11:00:00', 'UTC'));
        config(['marketing.use_outbox' => false]);

        $this->gateway = new class implements PushGateway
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
        $this->app->instance(PushGateway::class, $this->gateway);
    }

    private function customer(bool $offers = true, string $locale = 'fr', string $platform = 'android', string $name = 'Amani Kabeya'): Customer
    {
        $customer = Customer::factory()->create(['user_id' => User::factory()->create(['name' => $name])->id, 'name' => $name, 'notify_offers' => $offers]);
        DeviceToken::create([
            'user_id' => $customer->user_id, 'app' => 'customer', 'platform' => $platform, 'token' => 'tok-'.Str::random(8),
            'locale' => $locale, 'last_seen_at' => now(), 'install_id' => (string) Str::uuid(),
        ]);
        // A provable consent record goes with the switch (close-out A6):
        // campaigns only reach people who said yes to marketing.
        if ($offers) {
            app(Consents::class)->record(User::query()->findOrFail($customer->user_id), 'customer', ['marketing_push' => true], 'settings');
        }

        return $customer;
    }

    /** @param array<string, mixed> $overrides */
    private function campaign(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Weekend treat',
            'type' => 'one_off',
            'deep_link_type' => 'screen',
            'deep_link_target' => 'offers',
            'image_url' => 'https://cdn.example.com/treat.jpg',
            'variants' => [[
                'code' => 'A', 'split_percent' => 100,
                'title_en' => 'Hi {first_name}', 'body_en' => 'Free delivery this weekend.',
                'title_fr' => 'Bonjour {first_name}', 'body_fr' => 'Livraison gratuite ce week-end.',
            ]],
        ];
    }

    private function create(array $body): string
    {
        return (string) $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/marketing/campaigns', $body)->assertCreated()->json('data.id');
    }

    private function launch(string $id): TestResponse
    {
        return $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/marketing/campaigns/{$id}/launch");
    }

    #[Test]
    public function the_live_count_follows_the_rules_and_only_counts_customers_who_agreed_to_offers(): void
    {
        $regular = $this->customer(locale: 'en', platform: 'ios');
        Order::factory()->count(3)->create(['customer_id' => $regular->id, 'status' => OrderStatus::Delivered]);
        $this->customer(locale: 'fr');
        $this->customer(offers: false);

        $count = fn (array $rules) => $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/marketing/audience-preview', ['rules' => $rules])->assertOk()->json('data.people');

        $this->assertSame(2, $count([]));
        $this->assertSame(1, $count(['min_orders' => 2]));
        $this->assertSame(1, $count(['never_ordered' => true]));
        $this->assertSame(1, $count(['languages' => ['en']]));
        $this->assertSame(1, $count(['platforms' => ['android']]));
        $this->assertSame(0, $count(['lapsed_days' => 30]));

        // Rules that can match nobody are refused rather than saved.
        $this->actingAs($this->admin)->postJson('/api/v1/admin/marketing/audience-preview', ['rules' => ['never_ordered' => true, 'min_orders' => 1]])
            ->assertStatus(422);
    }

    #[Test]
    public function sending_now_writes_to_the_inbox_and_pushes_each_phone_in_its_language_personalised(): void
    {
        $fr = $this->customer(locale: 'fr', name: 'Amani Kabeya');
        $this->customer(locale: 'en', name: 'Grace Mbuyi');
        $this->customer(offers: false);

        $id = $this->create($this->campaign());
        $this->launch($id)->assertOk()->assertJsonPath('data.status', 'completed');

        $this->assertCount(2, $this->gateway->published);
        $titles = collect($this->gateway->published)->pluck('notification.deliveries.0.title')->sort()->values()->all();
        $this->assertSame(['Bonjour Amani', 'Hi Grace'], $titles);

        $push = $this->gateway->published[0]['notification'];
        $this->assertSame('campaign', $push['data']['type']);
        $this->assertSame('offers', $push['data']['deep_link_target']);
        $this->assertSame('https://cdn.example.com/treat.jpg', $push['data']['image']);
        $this->assertTrue(MarketingMessage::query()->where('public_id', $push['id'])->exists(), 'The push id is the message id.');

        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $fr->user_id)->where('type', 'campaign')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'marketing.campaign_launched')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'marketing.campaign_created')->exists());
    }

    #[Test]
    public function the_weekly_limit_skips_customers_who_already_had_enough(): void
    {
        $tired = $this->customer();
        $this->customer();

        $earlier = MarketingCampaign::factory()->create(['status' => 'completed']);
        $variant = $earlier->variants()->create(['code' => 'A', 'split_percent' => 100, 'title_en' => 'x', 'body_en' => 'x', 'title_fr' => 'x', 'body_fr' => 'x']);
        foreach ([1, 2] as $days) {
            MarketingMessage::factory()->create(['campaign_id' => $earlier->id, 'variant_id' => $variant->id, 'user_id' => $tired->user_id, 'sent_at' => now()->subDays($days)]);
        }

        $id = $this->create($this->campaign(['frequency_cap' => 2]));
        $this->launch($id)->assertOk();

        $this->assertCount(1, $this->gateway->published);
        $campaign = MarketingCampaign::query()->where('public_id', $id)->firstOrFail();
        $this->assertSame('capped', MarketingMessage::query()->where('campaign_id', $campaign->id)->where('user_id', $tired->user_id)->value('skip_reason'));
    }

    #[Test]
    public function quiet_hours_hold_a_message_until_morning_in_the_customers_time_zone_and_consent_is_asked_again(): void
    {
        // 22:30 in Kinshasa (UTC+1).
        $this->travelTo(CarbonImmutable::parse('2026-12-12 21:30:00', 'UTC'));
        $stays = $this->customer();
        $leaves = $this->customer();

        $id = $this->create($this->campaign());
        $this->launch($id)->assertOk();

        $this->assertCount(0, $this->gateway->published);
        $held = MarketingMessage::query()->where('user_id', $stays->user_id)->firstOrFail();
        $this->assertSame('deferred', $held->getAttribute('status'));
        $this->assertSame('2026-12-13T07:00:00+00:00', $held->getAttribute('deliver_after')->toIso8601String());

        // Withdrawn overnight: never sent.
        $leaves->forceFill(['notify_offers' => false])->save();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 07:01:00', 'UTC'));
        $this->artisan('marketing:tick')->assertSuccessful();

        $this->assertCount(1, $this->gateway->published);
        $this->assertSame('sent', $held->fresh()?->getAttribute('status'));
        $this->assertSame('no_consent', MarketingMessage::query()->where('user_id', $leaves->user_id)->value('skip_reason'));
    }

    #[Test]
    public function with_kafka_the_push_goes_through_the_outbox_in_the_push_service_format(): void
    {
        config(['marketing.use_outbox' => true]);
        $this->customer();

        $this->launch($this->create($this->campaign()))->assertOk();

        $this->assertCount(0, $this->gateway->published);
        $row = OutboxMessage::query()->where('type', 'push.notification')->sole();
        $this->assertSame('push.notifications', $row->getAttribute('topic'));
        $this->assertSame(1, $row->payload['schema']);
        $this->assertSame('customer', $row->payload['app']);
        $this->assertSame($row->getAttribute('event_id'), $row->payload['id']);
        $this->assertNotEmpty($row->payload['deliveries']);
    }

    #[Test]
    public function results_count_delivered_opened_and_ordered_within_24_hours_per_variant(): void
    {
        $buyer = $this->customer();
        $this->customer();

        $body = $this->campaign();
        $body['variants'][] = ['code' => 'B', 'split_percent' => 50] + $body['variants'][0];
        $body['variants'][0]['split_percent'] = 50;
        $id = $this->create($body);
        $this->launch($id)->assertOk();

        $message = MarketingMessage::query()->where('user_id', $buyer->user_id)->firstOrFail();
        app(PushResultHandler::class)->handle([
            'notification_id' => $message->getAttribute('public_id'), 'device_id' => 1, 'token' => 't', 'service' => 'fcm', 'status' => 'delivered',
        ]);
        $this->actingAs($buyer->user)->postJson("/api/v1/customer/campaign-messages/{$message->getAttribute('public_id')}/opened")->assertNoContent();

        $this->travel(2)->hours();
        Order::factory()->create(['customer_id' => $buyer->id, 'status' => OrderStatus::Placed, 'total_centimes' => 250000, 'currency' => 'CDF']);

        $data = $this->actingAs($this->admin)->getJson("/api/v1/admin/marketing/campaigns/{$id}")->assertOk()->json('data');
        $this->assertSame(2, $data['results']['sent']);
        $this->assertSame(1, $data['results']['delivered']);
        $this->assertSame(1, $data['results']['opened']);
        $this->assertSame(1, $data['results']['ordered_24h']);
        $this->assertSame(250000, $data['results']['order_totals_24h']['CDF']);
        $this->assertCount(2, $data['variants']);
    }

    #[Test]
    public function a_customer_gets_the_same_variant_every_time(): void
    {
        $campaign = MarketingCampaign::factory()->create();
        $campaign->variants()->create(['code' => 'A', 'split_percent' => 50, 'title_en' => 'a', 'body_en' => 'a', 'title_fr' => 'a', 'body_fr' => 'a']);
        $campaign->variants()->create(['code' => 'B', 'split_percent' => 50, 'title_en' => 'b', 'body_en' => 'b', 'title_fr' => 'b', 'body_fr' => 'b']);
        $variants = $campaign->variants()->get();

        $codes = [];
        foreach (range(1, 400) as $user) {
            $first = CampaignDelivery::variantFor($campaign->public_id, $user, $variants)->code;
            $this->assertSame($first, CampaignDelivery::variantFor($campaign->public_id, $user, $variants)->code);
            $codes[$first] = ($codes[$first] ?? 0) + 1;
        }

        // Roughly half each.
        $this->assertGreaterThan(140, $codes['A'] ?? 0);
        $this->assertGreaterThan(140, $codes['B'] ?? 0);
    }

    #[Test]
    public function launching_needs_the_permission_to_send_to_many_people(): void
    {
        $this->customer();
        $id = $this->create($this->campaign());

        $marketer = User::factory()->create();
        $marketer->givePermissionTo('admin.marketing.manage');

        $this->actingAs($marketer)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/marketing/campaigns/{$id}/launch")->assertForbidden();
        $this->actingAs($marketer)->getJson('/api/v1/admin/marketing/campaigns')->assertOk();

        $customer = $this->customer();
        $this->actingAs($customer->user)->getJson('/api/v1/admin/marketing/campaigns')->assertForbidden();
    }

    #[Test]
    public function a_launched_campaign_is_changed_only_by_someone_allowed_to_send_it(): void
    {
        // Security review: a person who may only prepare campaigns rewrote
        // one already approved and waiting for its time.
        $this->customer();
        $id = $this->create($this->campaign(['send_at' => now()->addHour()->toIso8601String()]));
        $this->launch($id)->assertOk()->assertJsonPath('data.status', 'scheduled');

        $marketer = User::factory()->create();
        $marketer->givePermissionTo('admin.marketing.manage');
        $rewritten = $this->campaign(['name' => 'Rewritten', 'send_at' => now()->addHour()->toIso8601String()]);
        $rewritten['variants'][0]['body_en'] = 'Something nobody approved.';

        $this->actingAs($marketer)->patchJson("/api/v1/admin/marketing/campaigns/{$id}", $rewritten)->assertForbidden();
        $this->assertSame('Weekend treat', MarketingCampaign::query()->where('public_id', $id)->value('name'));

        // A draft is still theirs to prepare; a sender may change a launched one.
        $draft = $this->create($this->campaign());
        $this->actingAs($marketer)->patchJson("/api/v1/admin/marketing/campaigns/{$draft}", $rewritten)->assertOk();
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/marketing/campaigns/{$id}", $rewritten)->assertOk()
            ->assertJsonPath('data.name', 'Rewritten');
    }

    #[Test]
    public function a_scheduled_campaign_starts_on_time_and_a_recurring_one_moves_to_its_next_day(): void
    {
        $this->customer();
        $once = $this->create($this->campaign(['send_at' => now()->addHour()->toIso8601String()]));
        $daily = $this->create($this->campaign(['name' => 'Lunch reminder', 'type' => 'recurring', 'recurrence' => 'daily', 'send_at' => now()->addHour()->toIso8601String()]));
        $this->launch($once)->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->launch($daily)->assertOk()->assertJsonPath('data.status', 'scheduled');

        $this->artisan('marketing:tick')->assertSuccessful();
        $this->assertCount(0, $this->gateway->published);

        $this->travel(61)->minutes();
        $this->artisan('marketing:tick')->assertSuccessful();

        // Two campaigns, but the second is within the weekly limit too: 2 sends.
        $this->assertCount(2, $this->gateway->published);
        $this->assertSame('completed', MarketingCampaign::query()->where('public_id', $once)->value('status'));
        $recurring = MarketingCampaign::query()->where('public_id', $daily)->firstOrFail();
        $this->assertSame('running', $recurring->status);
        $this->assertSame('2026-12-13T12:00:00+00:00', $recurring->next_run_at?->toIso8601String());
    }

    #[Test]
    public function an_abandoned_bag_reminder_goes_once_to_a_customer_who_left_a_priced_bag(): void
    {
        $left = $this->customer();
        $ordered = $this->customer();
        $branch = Branch::factory()->create();

        foreach ([$left, $ordered] as $customer) {
            DB::table('order_quotes')->insert([
                'public_id' => (string) Str::uuid(), 'customer_id' => $customer->id, 'branch_id' => $branch->id,
                'cart_hash' => 'c', 'menu_hash' => 'm', 'pricing' => '{}', 'total_centimes' => 1000,
                'expires_at' => now()->addMinutes(10), 'created_at' => now()->subMinutes(50),
            ]);
        }
        Order::factory()->create(['customer_id' => $ordered->id, 'branch_id' => $branch->id, 'created_at' => now()->subMinutes(40)]);

        $id = $this->create($this->campaign(['name' => 'Your bag misses you', 'type' => 'automated', 'trigger' => 'abandoned_bag', 'trigger_delay' => 45]));
        $this->launch($id)->assertOk()->assertJsonPath('data.status', 'running');

        $this->artisan('marketing:triggers')->assertSuccessful();
        $this->artisan('marketing:triggers')->assertSuccessful();

        $this->assertCount(1, $this->gateway->published);
        $this->assertSame((string) $left->user_id, explode(':', $this->gateway->published[0]['key'])[1]);
    }

    #[Test]
    public function a_test_send_only_reaches_the_staff_test_list_and_is_not_counted(): void
    {
        $staff = $this->customer(offers: false);
        $staff->forceFill(['phone' => '+243810000001'])->save();
        $this->customer();

        $id = $this->create($this->campaign());
        $this->actingAs($this->admin)->postJson("/api/v1/admin/marketing/campaigns/{$id}/test")->assertStatus(422);

        $this->actingAs($this->admin)->postJson('/api/v1/admin/marketing/test-recipients', ['phone' => '+243810000001'])->assertNoContent();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/marketing/campaigns/{$id}/test")->assertOk()->assertJsonPath('data.sent', 1);

        $this->assertCount(1, $this->gateway->published);
        $this->assertStringStartsWith('[Test] ', $this->gateway->published[0]['notification']['deliveries'][0]['title']);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/marketing/campaigns/{$id}")->assertJsonPath('data.results.sent', 0);
    }

    #[Test]
    public function turning_offers_off_in_the_app_is_remembered_with_its_time(): void
    {
        $customer = $this->customer();

        $this->actingAs($customer->user)->patchJson('/api/v1/customer/notification-settings', ['offers' => false])
            ->assertOk()->assertJsonPath('data.offers', false)->assertJsonPath('data.offers_changed_at', now()->toIso8601String());

        $this->assertSame(0, app(Campaigns::class)->preview([])['people']);
    }
}
