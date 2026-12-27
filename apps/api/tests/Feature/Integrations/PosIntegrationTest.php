<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Application\Events\DomainEvents;
use App\Application\Integrations\PosAttention;
use App\Application\Integrations\PosConnections;
use App\Application\Integrations\PosEventFanout;
use App\Application\Integrations\PosPayloads;
use App\Application\Partners\PartnerApps;
use App\Application\Partners\PartnerScopes;
use App\Application\Partners\WebhookFanout;
use App\Application\Partners\WebhookSender;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\HostResolver;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PosConnection;
use App\Models\PosOrder;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The POS integration (docs/integrations/pos-api.md): connections made by
 * an administrator and switched on by the restaurant, events to the POS
 * (signed, in order per order), the POS API (orders, store, snooze), the
 * kitchen portal's fallback, and the sandbox.
 */
final class PosIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Restaurant $restaurant;

    private Branch $branch;

    private PartnerApp $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config([
            'events.outbox.enabled' => true,
            'partners.webhooks.enabled' => true,
            'services.kafka.brokers' => [],
        ]);

        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return str_ends_with($host, '.example') ? ['93.184.216.34'] : [];
            }
        });

        $this->admin = User::factory()->admin()->create();
        $this->owner = User::factory()->owner()->create();
        $this->restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $this->restaurant->id]);
        // Open all day, every day.
        foreach (range(0, 6) as $day) {
            BranchHour::create(['branch_id' => $this->branch->id, 'weekday' => $day, 'opens_at' => '00:00:00', 'closes_at' => '23:59:00']);
        }
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $this->owner->id]);
        $this->provider = app(PartnerApps::class)->create(['name' => 'Kitchen POS', 'scopes' => [PartnerScopes::POS]], $this->admin);
    }

    /** @return array{0: PosConnection, 1: string, 2: string} connection, key, secret */
    private function connected(string $environment = PosConnection::PRODUCTION, ?Branch $branch = null): array
    {
        $service = app(PosConnections::class);
        $connection = $service->create($this->provider, $branch ?? $this->branch, $environment, $this->admin);
        $service->enable($connection, $this->owner);
        $key = $service->issueKey($connection, 'Till', $this->owner)['key'];
        $secret = (string) $service->setWebhook($connection, 'https://till.example/hooks', PosPayloads::EVENT_TYPES, $this->owner)['secret'];

        return [$connection->fresh(), $key, $secret];
    }

    private function pos(string $key): self
    {
        return $this->withHeader('Authorization', 'Bearer '.$key);
    }

    private function order(array $attributes = []): Order
    {
        $order = Order::factory()->create(['branch_id' => $this->branch->id, 'placed_at' => now()] + $attributes);
        OrderItem::factory()->create(['order_id' => $order->id, 'name' => 'Lab Classic', 'quantity' => 2, 'unit_price_centimes' => 850000, 'line_total_centimes' => 1700000, 'notes' => 'No onions']);

        return $order;
    }

    private function fanOut(): void
    {
        app(WebhookFanout::class)->run();
    }

    #[Test]
    public function an_administrator_connects_a_branch_and_the_restaurant_switches_it_on(): void
    {
        $made = $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/integrations/connections', [
                'provider_id' => $this->provider->public_id, 'branch_id' => $this->branch->public_id, 'environment' => 'production',
            ])->assertCreated()->json('data');

        $this->assertSame('pending', $made['status']);
        $this->assertSame($made['id'], $made['location_id']);

        // A second production connection on the branch is refused.
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/integrations/connections', [
                'provider_id' => $this->provider->public_id, 'branch_id' => $this->branch->public_id, 'environment' => 'production',
            ])->assertStatus(422);

        $base = "/api/v1/owner/branches/{$this->branch->public_id}/integration";
        $this->actingAs($this->owner)->getJson($base)->assertOk()->assertJsonPath('data.connection.status', 'pending');
        $this->actingAs($this->owner)->postJson("{$base}/enable", ['auto_accept' => true])->assertOk()
            ->assertJsonPath('data.connection.status', 'active')->assertJsonPath('data.connection.auto_accept', true);

        $key = $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$base}/keys", ['name' => 'Till'])->assertCreated()->json('data.key');
        $this->assertMatchesRegularExpression('/^tlp_[a-z0-9]{12}_[A-Za-z0-9]{40}$/', $key);

        $hook = $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->putJson("{$base}/webhook", ['url' => 'https://till.example/hooks', 'event_types' => ['order.created', 'order.cancelled']])
            ->assertOk()->json('data');
        $this->assertStringStartsWith('whsec_', $hook['secret']);

        // Shown once: the page never shows the key or the secret again.
        $page = $this->actingAs($this->owner)->getJson($base)->assertOk()->json('data.connection');
        $this->assertStringNotContainsString($key, json_encode($page));
        $this->assertStringNotContainsString($hook['secret'], json_encode($page));
        $this->assertSame(['order.created', 'order.cancelled'], $page['webhook']['event_types']);

        // The key works against the location.
        $this->pos($key)->getJson("/api/v1/pos/locations/{$made['id']}")->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.branch.name', $this->branch->name);
    }

    #[Test]
    public function kitchen_staff_cannot_manage_the_connection_but_see_the_fallback(): void
    {
        $this->connected();
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id]);

        $this->actingAs($staff)->getJson("/api/v1/owner/branches/{$this->branch->public_id}/integration")->assertForbidden();
        $this->actingAs($staff)->getJson("/api/v1/owner/branches/{$this->branch->public_id}/integration/attention")->assertOk()
            ->assertJsonPath('data.connected', true);
    }

    #[Test]
    public function the_pos_api_checks_the_key_and_the_location(): void
    {
        [$connection, $key] = $this->connected();
        $url = "/api/v1/pos/locations/{$connection->public_id}";

        $this->getJson($url)->assertUnauthorized();
        $this->pos('tlp_aaaaaaaaaaaa_'.str_repeat('x', 40))->getJson($url)->assertUnauthorized();

        // Another provider's key: the location does not exist for it.
        $other = app(PartnerApps::class)->create(['name' => 'Other POS', 'scopes' => [PartnerScopes::POS]], $this->admin);
        $otherKey = app(PartnerApps::class)->issueKey($other, 'k', $this->admin)['key'];
        $this->pos($otherKey)->getJson($url)->assertNotFound();

        // A key for one location does not open another location of the same provider.
        [$second] = $this->connected(branch: Branch::factory()->create(['restaurant_id' => $this->restaurant->id]));
        $this->pos($key)->getJson("/api/v1/pos/locations/{$second->public_id}")->assertNotFound();

        // A provider-wide key opens every location of its provider.
        $wide = app(PartnerApps::class)->issueKey($this->provider, 'wide', $this->admin)['key'];
        $this->pos($wide)->getJson("/api/v1/pos/locations/{$second->public_id}")->assertOk();

        // A partner app without the POS scope is refused.
        $reader = app(PartnerApps::class)->create(['name' => 'Reader', 'scopes' => ['orders:read'], 'restaurant_ids' => [$this->restaurant->public_id]], $this->admin);
        $readerKey = app(PartnerApps::class)->issueKey($reader, 'k', $this->admin)['key'];
        $this->pos($readerKey)->getJson($url)->assertForbidden();

        // A location key cannot read the partner API.
        $this->pos($key)->getJson('/api/v1/partner/orders')->assertForbidden();

        // A switched-off location may be read, not changed.
        app(PosConnections::class)->disable($connection, $this->owner);
        $this->pos($key)->getJson($url)->assertOk()->assertJsonPath('data.status', 'disabled');
        $this->pos($key)->putJson("{$url}/store/busy", ['extra_minutes' => 10, 'minutes' => 30])
            ->assertForbidden()->assertJsonPath('error.details.reason', 'connection_not_active');
    }

    #[Test]
    public function a_new_order_reaches_the_pos_signed_with_everything_the_kitchen_needs(): void
    {
        [$connection, , $secret] = $this->connected();
        Customer::query()->whereKey($this->order()->customer_id)->update(['name' => 'Amani Kabila']);
        $order = Order::query()->latest('id')->firstOrFail();
        DB::transaction(fn () => app(DomainEvents::class)->orderPlaced($order));

        Http::fake(['*' => Http::response('', 200)]);
        $this->fanOut();
        $result = app(WebhookSender::class)->sendDue();

        $this->assertSame(1, $result['sent']);
        $delivery = PartnerWebhookDelivery::query()->where('event_type', 'order.created')->sole();
        $this->assertSame($order->public_id, $delivery->ordering_key);
        $data = $delivery->payload['data']['order'];
        $this->assertSame('pos.order.created.v1', $delivery->payload['schema']);
        $this->assertSame($connection->public_id, $delivery->payload['location_id']);
        $this->assertSame(['first_name' => 'Amani'], $data['customer']);
        $this->assertSame('No onions', $data['items'][0]['notes']);
        $this->assertSame(2, $data['items'][0]['quantity']);
        $this->assertArrayHasKey('cash_to_collect_centimes', $data['payment']);
        $this->assertSame('delivery', $data['fulfilment']);
        // No address or phone: only the area.
        $this->assertStringNotContainsString('phone', json_encode($data));

        Http::assertSent(function (HttpRequest $request) use ($secret): bool {
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header(WebhookSender::SIGNATURE_HEADER)[0] ?? '', $m);

            return $request->url() === 'https://till.example/hooks'
                && hash_equals(hash_hmac('sha256', $m[1].'.'.$request->body(), $secret), $m[2]);
        });

        $this->assertNotNull(PosOrder::query()->where('order_id', $order->id)->value('sent_at'));
    }

    #[Test]
    public function an_order_waiting_for_its_payment_is_sent_once_paid(): void
    {
        $this->connected();
        $order = $this->order(['payment_due_at' => now()->addMinutes(10)]);
        DB::transaction(fn () => app(DomainEvents::class)->orderPlaced($order));
        $this->fanOut();
        $this->assertSame(0, PartnerWebhookDelivery::query()->count());

        $order->forceFill(['paid_at' => now()])->save();
        DB::transaction(fn () => app(DomainEvents::class)->orderStatusChanged($order, 'placed', 'placed'));
        $this->fanOut();
        $this->assertSame(['order.created'], PartnerWebhookDelivery::query()->pluck('event_type')->all());
    }

    #[Test]
    public function the_pos_accepts_moves_and_refuses_orders(): void
    {
        [$connection, $key] = $this->connected();
        $order = $this->order();
        $base = "/api/v1/pos/locations/{$connection->public_id}/orders/{$order->public_id}";

        $accepted = $this->pos($key)->postJson("{$base}/accept", ['prep_minutes' => 15, 'pos_order_id' => 'R-1001'])->assertOk()->json('data');
        $this->assertSame('accepted', $accepted['status']);
        $this->assertSame('R-1001', $accepted['pos_order_id']);
        $this->assertNotNull($accepted['estimated_ready_at']);
        $this->assertSame(15, PosOrder::query()->where('order_id', $order->id)->value('prep_minutes'));
        // The POS's minutes reach the order itself: the customer's arrival
        // window and lock-screen card follow them (close-out).
        $this->assertSame(15, $order->fresh()->preparation_minutes);
        $this->assertNotNull($order->fresh()->estimated_ready_at);

        // Again: not an error.
        $this->pos($key)->postJson("{$base}/accept")->assertOk()->assertJsonPath('data.status', 'accepted');

        // Ready from accepted goes through preparing.
        $this->pos($key)->postJson("{$base}/status", ['status' => 'ready'])->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertSame(['accepted', 'preparing', 'ready'], $order->events()->orderBy('id')->pluck('to_status')->all());

        // The driver's pickup is not the POS's to say.
        $this->pos($key)->postJson("{$base}/status", ['status' => 'picked_up'])->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');

        // Refusing a new order cancels it with the customer's reason.
        $other = $this->order();
        $this->pos($key)->postJson("/api/v1/pos/locations/{$connection->public_id}/orders/{$other->public_id}/reject", ['reason' => 'too_busy', 'note' => 'Rush'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancellation.code', 'too_busy');

        // Another branch's order does not exist for this location.
        $elsewhere = Order::factory()->create();
        $this->pos($key)->postJson("/api/v1/pos/locations/{$connection->public_id}/orders/{$elsewhere->public_id}/accept")->assertNotFound();
    }

    #[Test]
    public function the_kitchen_reports_a_delay_and_the_customer_is_told(): void
    {
        [$connection, $key] = $this->connected();
        $customer = Customer::factory()->create(['user_id' => User::factory()->create()->id]);
        $order = $this->order(['customer_id' => $customer->id]);
        $base = "/api/v1/pos/locations/{$connection->public_id}/orders/{$order->public_id}";

        // Not accepted yet: nothing to delay.
        $this->pos($key)->postJson("{$base}/delay", ['extra_minutes' => 10])->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');

        $this->pos($key)->postJson("{$base}/accept", ['prep_minutes' => 15])->assertOk();
        $ready = $order->fresh()->estimated_ready_at;
        $arrival = $order->fresh()->estimated_arrival_at;

        $delayed = $this->pos($key)->postJson("{$base}/delay", ['extra_minutes' => 10])->assertOk()->json('data');

        $moved = $ready->diffInSeconds($order->fresh()->estimated_ready_at, false);
        $this->assertTrue($moved >= 540 && $moved <= 660, "moved {$moved}s");
        $this->assertSame(25, $order->fresh()->preparation_minutes);
        $this->assertNotNull($delayed['estimated_ready_at']);
        if ($arrival !== null) {
            $this->assertTrue($order->fresh()->estimated_arrival_at->gt($arrival));
        }
        $this->assertTrue(DB::table('user_notifications')->where('user_id', $customer->user_id)->where('title_key', 'Running a little late')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'order.delayed_by_pos')->exists());

        // A small delay moves the time without a notification.
        $this->pos($key)->postJson("{$base}/delay", ['extra_minutes' => 2])->assertOk();
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $customer->user_id)->where('title_key', 'Running a little late')->count());

        $this->pos($key)->postJson("{$base}/delay", ['extra_minutes' => 0])->assertStatus(422);
    }

    #[Test]
    public function a_pickup_order_is_collected_from_the_pos(): void
    {
        [$connection, $key] = $this->connected();
        $order = $this->order(['fulfilment' => 'pickup']);

        $this->pos($key)->postJson("/api/v1/pos/locations/{$connection->public_id}/orders/{$order->public_id}/status", ['status' => 'picked_up'])
            ->assertOk()->assertJsonPath('data.status', 'delivered');
    }

    #[Test]
    public function a_retried_call_gets_the_first_answer(): void
    {
        [$connection, $key] = $this->connected();
        $order = $this->order();
        $url = "/api/v1/pos/locations/{$connection->public_id}/orders/{$order->public_id}/accept";

        $first = $this->pos($key)->withHeader('Idempotency-Key', 'abc-1')->postJson($url, ['prep_minutes' => 10])->assertOk();
        $this->pos($key)->withHeader('Idempotency-Key', 'abc-1')->postJson($url, ['prep_minutes' => 10])
            ->assertOk()->assertHeader('Idempotent-Replay', 'true')->assertJsonPath('data.status', $first->json('data.status'));
        $this->pos($key)->withHeader('Idempotency-Key', 'abc-1')->postJson($url, ['prep_minutes' => 30])
            ->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(1, $order->events()->count());

        // Kept for a day: then pruned, and the key may be used again.
        $this->travel(25)->hours();
        $this->assertSame(1, app(PosEventFanout::class)->prune());
        $this->pos($key)->withHeader('Idempotency-Key', 'abc-1')->postJson($url, ['prep_minutes' => 30])->assertOk();
    }

    #[Test]
    public function events_of_one_order_are_sent_in_order(): void
    {
        [$connection] = $this->connected();
        $order = $this->order();
        DB::transaction(fn () => app(DomainEvents::class)->orderPlaced($order));
        $this->fanOut();
        $order->forceFill(['status' => OrderStatus::Cancelled, 'cancellation_code' => 'too_busy'])->save();
        DB::transaction(fn () => app(DomainEvents::class)->orderStatusChanged($order, 'placed', 'cancelled'));
        $this->fanOut();

        $this->assertSame(['order.created', 'order.cancelled'], PartnerWebhookDelivery::query()->orderBy('id')->pluck('event_type')->all());

        // The first fails: the second waits for it instead of overtaking it.
        $answer = 500;
        Http::fake(function () use (&$answer) {
            return Http::response('', $answer);
        });
        app(WebhookSender::class)->sendDue();
        $this->assertSame(['failed', 'pending'], PartnerWebhookDelivery::query()->orderBy('id')->pluck('status')->all());

        $this->travel(2)->minutes();
        $answer = 200;
        app(WebhookSender::class)->sendDue();
        app(WebhookSender::class)->sendDue();
        $this->assertSame(['succeeded', 'succeeded'], PartnerWebhookDelivery::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame($connection->partner_webhook_endpoint_id, PartnerWebhookDelivery::query()->first()?->partner_webhook_endpoint_id);
    }

    #[Test]
    public function the_partner_fanout_leaves_pos_endpoints_alone_and_nothing_goes_to_a_switched_off_connection(): void
    {
        [$connection] = $this->connected();
        app(PosConnections::class)->disable($connection, $this->owner);
        $order = $this->order();
        DB::transaction(fn () => app(DomainEvents::class)->orderPlaced($order));
        $this->fanOut();

        $this->assertSame(0, PartnerWebhookDelivery::query()->count());
    }

    #[Test]
    public function a_delivery_queued_before_the_connection_was_switched_off_is_set_aside(): void
    {
        [$connection] = $this->connected();
        $order = $this->order();
        DB::transaction(fn () => app(DomainEvents::class)->orderPlaced($order));
        $this->fanOut();
        app(PosConnections::class)->disable($connection, $this->owner);

        Http::fake();
        app(WebhookSender::class)->sendDue();

        Http::assertNothingSent();
        $this->assertSame('dead', PartnerWebhookDelivery::query()->sole()->status);
    }

    #[Test]
    public function the_store_follows_the_pos_and_the_pos_hears_of_store_changes(): void
    {
        [$connection, $key] = $this->connected();
        $base = "/api/v1/pos/locations/{$connection->public_id}";

        $this->pos($key)->putJson("{$base}/store/busy", ['extra_minutes' => 20, 'minutes' => 60])->assertOk()
            ->assertJsonPath('data.busy.extra_minutes', 20);
        $this->assertTrue($this->branch->fresh()->isBusy());
        $this->pos($key)->deleteJson("{$base}/store/busy")->assertOk()->assertJsonPath('data.busy', null);

        $this->pos($key)->putJson("{$base}/store/status", ['status' => 'closed', 'until' => now()->addHour()->toIso8601String(), 'reason' => 'Gas cut'])->assertOk();
        $this->assertSame(1, BranchClosure::query()->where('branch_id', $this->branch->id)->where('ends_at', '>', now())->count());

        // The store's state is compared with the last one sent: paused now.
        Cache::flush();
        $this->assertSame(1, app(PosEventFanout::class)->checkStores());
        $event = PartnerWebhookDelivery::query()->where('event_type', 'store.status_changed')->sole();
        $this->assertSame('paused', $event->payload['data']['status']);
        $this->assertSame('open', $event->payload['data']['previous']);
        $this->assertSame(0, app(PosEventFanout::class)->checkStores());

        $this->pos($key)->putJson("{$base}/store/status", ['status' => 'open'])->assertOk();
        $this->assertSame(0, BranchClosure::query()->where('branch_id', $this->branch->id)->where('ends_at', '>', now())->count());
    }

    #[Test]
    public function dishes_are_paused_and_unpaused_by_plu(): void
    {
        [$connection, $key] = $this->connected();
        $category = MenuCategory::factory()->create(['restaurant_id' => $this->restaurant->id]);
        $item = MenuItem::factory()->create(['menu_category_id' => $category->id, 'external_id' => 'PLU-1']);
        $base = "/api/v1/pos/locations/{$connection->public_id}/items";

        $this->pos($key)->postJson("{$base}/snooze", ['plus' => ['PLU-1', 'NOPE'], 'until' => now()->addHours(2)->toIso8601String()])->assertOk()
            ->assertJsonPath('data.snoozed', ['PLU-1'])->assertJsonPath('data.not_found', ['NOPE']);
        $setting = DB::table('branch_menu_items')->where('branch_id', $this->branch->id)->where('menu_item_id', $item->id)->first();
        $this->assertSame('out_of_stock_until_open', $setting->availability);
        $this->assertNotNull($setting->out_of_stock_until);

        $this->pos($key)->postJson("{$base}/unsnooze", ['plus' => ['PLU-1']])->assertOk()->assertJsonPath('data.unsnoozed', ['PLU-1']);
        $this->assertSame('available', DB::table('branch_menu_items')->where('menu_item_id', $item->id)->value('availability'));

        $this->pos($key)->postJson("{$base}/snooze", ['plus' => ['NOPE']])->assertStatus(422);
    }

    #[Test]
    public function the_kitchen_portal_rings_for_orders_the_pos_did_not_take(): void
    {
        [$connection] = $this->connected();
        $order = $this->order(['placed_at' => now()]);
        DB::transaction(fn () => app(DomainEvents::class)->orderPlaced($order));
        $this->fanOut();

        $attention = app(PosAttention::class);
        $this->assertTrue($attention->forBranch($this->branch)['healthy']);
        $this->assertSame([], $attention->forBranch($this->branch)['orders']);

        // Not received after the fallback delay: rung.
        $this->travel(2)->minutes();
        $this->assertSame([['id' => $order->public_id, 'reason' => 'not_delivered']], $attention->forBranch($this->branch)['orders']);

        // Received, but nobody accepted it in time: rung.
        PartnerWebhookDelivery::query()->update(['status' => 'succeeded']);
        $this->assertSame([], $attention->forBranch($this->branch)['orders']);
        $this->travel(5)->minutes();
        $this->assertSame('not_accepted', $attention->forBranch($this->branch)['orders'][0]['reason']);

        // The address switched off: everything not received rings at once, and the portal says why.
        $fresh = $this->order(['placed_at' => now()]);
        DB::table('partner_webhook_endpoints')->where('id', $connection->partner_webhook_endpoint_id)->update(['disabled_at' => now()]);
        $state = $attention->forBranch($this->branch);
        $this->assertFalse($state['healthy']);
        $this->assertSame('address_off', $state['problem']);
        $this->assertContains(['id' => $fresh->public_id, 'reason' => 'pos_unreachable'], $state['orders']);
    }

    #[Test]
    public function test_events_and_the_delivery_log_with_resend(): void
    {
        [$connection] = $this->connected();
        $base = "/api/v1/owner/branches/{$this->branch->public_id}/integration";

        $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("{$base}/test")->assertStatus(202)
            ->assertJsonPath('data.event_type', 'test.ping');

        Http::fake(['*' => Http::response('nope', 503)]);
        app(WebhookSender::class)->sendDue();

        $log = $this->actingAs($this->owner)->getJson("{$base}/deliveries")->assertOk()->json('data');
        $this->assertSame('failed', $log[0]['status']);
        $this->assertSame(503, $log[0]['response_code']);
        $this->assertSame(1, $log[0]['attempts']);

        $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("{$base}/deliveries/{$log[0]['id']}/resend")
            ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.attempts', 0);

        $health = $this->actingAs($this->admin)->getJson("/api/v1/admin/integrations/connections/{$connection->public_id}")->assertOk()->json('data');
        $this->assertSame(1, $health['health']['pending']);
        $this->assertCount(1, $health['deliveries']);
        // For the admin page: the restaurant, its tills to switch between, timing.
        $this->assertSame($this->branch->restaurant->public_id, $health['branch']['restaurant_id']);
        $this->assertSame([['id' => $connection->public_id, 'branch' => (string) $this->branch->name]], $health['siblings']);
        $this->assertArrayHasKey('average_ms', $health['health']);
        $this->assertSame(0, $health['health']['retried_ok']);

        // Admin stops a key at once, and gives the till a new signing secret (shown once).
        $key = $health['keys'][0]['id'] ?? null;
        if ($key !== null) {
            $after = $this->actingAs($this->admin)->postJson("/api/v1/admin/integrations/connections/{$connection->public_id}/keys/{$key}/revoke")->assertOk()->json('data');
            $this->assertFalse($after['keys'][0]['active']);
        }
        $secret = $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/integrations/connections/{$connection->public_id}/rotate-secret")->assertOk()->json('data.secret');
        $this->assertStringStartsWith('whsec_', $secret);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/integrations')->assertOk()
            ->assertJsonPath('data.providers.0.name', 'Kitchen POS')->assertJsonPath('data.providers.0.connections', 1);
    }

    #[Test]
    public function removing_a_connection_stops_its_keys(): void
    {
        [$connection, $key] = $this->connected();
        $this->actingAs($this->admin)->deleteJson("/api/v1/admin/integrations/connections/{$connection->public_id}")->assertNoContent();

        $this->pos($key)->getJson("/api/v1/pos/locations/{$connection->public_id}")->assertUnauthorized();
        $this->assertNotNull($connection->fresh()->removed_at);
    }
}
