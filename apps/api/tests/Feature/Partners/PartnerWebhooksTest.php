<?php

declare(strict_types=1);

namespace Tests\Feature\Partners;

use App\Application\Dispatch\DispatchService;
use App\Application\Events\DomainEvents;
use App\Application\Events\OutboxRelay;
use App\Application\Partners\PartnerApps;
use App\Application\Partners\PartnerScopes;
use App\Application\Partners\WebhookFanout;
use App\Application\Partners\WebhookSender;
use App\Application\Partners\WebhookUrlGuard;
use App\Domain\Providers\HostResolver;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboxMessage;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\JsonSchema;
use Tests\TestCase;

/**
 * Partner webhooks (tracker G-126): from the domain-event outbox, only to
 * partners of the event's restaurant, signed, retried with growing waits,
 * switched off after repeated failures, and never sent to a private address.
 */
final class PartnerWebhooksTest extends TestCase
{
    use RefreshDatabase;

    /** What host names resolve to in these tests. */
    private array $dns = ['hooks.partner.example' => ['93.184.216.34']];

    private User $admin;

    private Restaurant $mine;

    private Order $myOrder;

    private Order $theirOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config([
            'events.outbox.enabled' => true,
            'partners.webhooks.enabled' => true,
            'services.kafka.brokers' => [],
        ]);

        $test = $this;
        $this->app->instance(HostResolver::class, new class($test) implements HostResolver
        {
            public function __construct(private readonly PartnerWebhooksTest $test) {}

            public function resolve(string $host): array
            {
                return $this->test->lookup($host);
            }
        });

        $this->admin = User::factory()->admin()->create();
        $this->mine = Restaurant::factory()->create();
        $theirs = Restaurant::factory()->create();
        $this->myOrder = Order::factory()->create(['branch_id' => Branch::factory()->create(['restaurant_id' => $this->mine->id])->id]);
        $this->theirOrder = Order::factory()->create(['branch_id' => Branch::factory()->create(['restaurant_id' => $theirs->id])->id]);
    }

    /** @return list<string> */
    public function lookup(string $host): array
    {
        return $this->dns[$host] ?? [];
    }

    /** @return array{0: PartnerApp, 1: PartnerWebhookEndpoint, 2: string} */
    private function endpoint(array $types = ['order.placed', 'order.status_changed']): array
    {
        $app = app(PartnerApps::class)->create([
            'name' => 'Kitchen POS', 'scopes' => ['orders:read'], 'restaurant_ids' => [$this->mine->public_id],
        ], $this->admin);
        $added = app(PartnerApps::class)->addEndpoint($app, 'https://hooks.partner.example/tastylife', $types, $this->admin);

        return [$app, $added['model'], $added['secret']];
    }

    private function placed(Order $order): void
    {
        DB::transaction(fn () => app(DomainEvents::class)->orderPlaced($order));
    }

    #[Test]
    public function an_event_is_sent_signed_only_to_partners_of_its_restaurant(): void
    {
        [, $endpoint, $secret] = $this->endpoint();
        $this->placed($this->myOrder);
        $this->placed($this->theirOrder);
        Http::fake(['*' => Http::response('', 204)]);

        app(WebhookFanout::class)->run();
        $result = app(WebhookSender::class)->sendDue();

        $this->assertSame(['sent' => 1, 'failed' => 0], $result);
        $delivery = PartnerWebhookDelivery::query()->sole();
        $this->assertSame(PartnerWebhookDelivery::SUCCEEDED, $delivery->status);
        $this->assertSame($this->myOrder->public_id, $delivery->payload['data']['order_id']);

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) use ($secret, $delivery): bool {
            $header = $request->header(WebhookSender::SIGNATURE_HEADER)[0] ?? '';
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m);

            return $request->url() === 'https://hooks.partner.example/tastylife'
                && $request->method() === 'POST'
                && $m !== []
                && hash_equals(hash_hmac('sha256', $m[1].'.'.$request->body(), $secret), $m[2])
                && $request->header('TastyLife-Event-Type')[0] === 'order.placed'
                && $request->header('TastyLife-Event-Id')[0] === $delivery->event_id
                && json_decode($request->body(), true)['type'] === 'order.placed';
        });

        // Read once; with no Kafka, the webhook worker is the outbox's only reader.
        $this->assertSame(0, OutboxMessage::query()->whereNull('webhooks_at')->count());
        $this->assertSame(0, OutboxMessage::query()->where('status', OutboxMessage::PENDING)->count());
        $this->assertSame(0, app(WebhookFanout::class)->run());
        $this->assertSame(1, PartnerWebhookDelivery::query()->count());
        $this->assertSame(0, $endpoint->fresh()->consecutive_failures);
    }

    #[Test]
    public function the_partner_gets_no_customer_id_no_driver_pay_and_no_request_id(): void
    {
        // Review of PR #48, matching docs/api/partner.md.
        $this->endpoint(['order.placed', 'delivery.created']);
        $this->placed($this->myOrder);
        app(DispatchService::class)->dispatch($this->myOrder->fresh());
        $this->assertNotNull(OutboxMessage::query()->where('type', 'order.placed')->sole()->payload['data']['customer_id']);

        app(WebhookFanout::class)->run();

        $placed = PartnerWebhookDelivery::query()->where('event_type', 'order.placed')->sole()->payload;
        $created = PartnerWebhookDelivery::query()->where('event_type', 'delivery.created')->sole()->payload;
        $this->assertArrayNotHasKey('request_id', $placed);
        $this->assertArrayNotHasKey('customer_id', $placed['data']);
        $this->assertSame($this->myOrder->public_id, $placed['data']['order_id']);
        $this->assertArrayNotHasKey('payout_centimes', $created['data']);
        $this->assertArrayNotHasKey('payout_currency', $created['data']);
    }

    #[Test]
    public function partners_receive_what_the_partner_schemas_describe_and_no_driver_id(): void
    {
        // Review of PR #60: partner bodies said "order.placed.v1" and the
        // like, whose schemas require the very fields partners do not get;
        // and the driver's id, the same across restaurants, was still sent.
        $app = app(PartnerApps::class)->create(['name' => 'Platform', 'scopes' => ['orders:read'], 'platform_wide' => true], $this->admin);
        app(PartnerApps::class)->addEndpoint($app, 'https://hooks.partner.example/all', PartnerScopes::EVENT_TYPES, $this->admin);

        $order = $this->myOrder;
        OrderItem::create([
            'order_id' => $order->id, 'menu_item_id' => null, 'name' => 'Lab Classic',
            'unit_price_centimes' => 850000, 'quantity' => 2, 'line_total_centimes' => 1700000,
        ]);
        $driver = Driver::factory()->create();
        $delivery = (new Delivery)->forceFill([
            'public_id' => (string) Str::uuid(), 'order_id' => $order->id, 'driver_id' => $driver->id,
            'stage' => 'assigned', 'payout_centimes' => 150000, 'payout_currency' => 'CDF',
        ]);
        $payment = (new Payment)->forceFill([
            'public_id' => (string) Str::uuid(), 'order_id' => $order->id, 'provider' => 'orange',
            'method' => 'orange_money', 'amount_centimes' => 1950000, 'currency' => 'CDF', 'purpose' => 'order',
        ]);
        DB::transaction(function () use ($order, $delivery, $payment): void {
            $events = app(DomainEvents::class);
            $events->orderPlaced($order);
            $events->orderStatusChanged($order, 'placed', 'accepted', $this->admin);
            $events->deliveryCreated($delivery);
            $events->deliveryAssigned($delivery);
            $events->deliveryStageChanged($delivery, 'assigned', 'toRestaurant', 'driver');
            $events->paymentStatusChanged($payment, null, 'pending');
        });

        app(WebhookFanout::class)->run();

        $schemas = JsonSchema::partnerEvents();
        $deliveries = PartnerWebhookDelivery::query()->orderBy('id')->get();
        $this->assertSame(PartnerScopes::EVENT_TYPES, $deliveries->pluck('event_type')->all());

        foreach ($deliveries as $sent) {
            $body = $sent->payload;
            $this->assertSame("partner.{$sent->event_type}.v1", $body['schema']);
            $this->assertSame([], $schemas->errors($body['schema'].'.schema.json', $body), $sent->event_type);
            $this->assertEqualsCanonicalizing(['schema', 'envelope', 'id', 'type', 'version', 'occurred_at', 'aggregate', 'data'], array_keys($body));
            $this->assertEqualsCanonicalizing(PartnerScopes::PARTNER_FIELDS[$sent->event_type], array_keys($body['data']));

            $flat = json_encode($body, JSON_THROW_ON_ERROR);
            foreach ([$driver->public_id, $this->admin->public_id, (string) $order->customer?->public_id] as $person) {
                $this->assertStringNotContainsString($person, $flat, $sent->event_type);
            }
            $this->assertArrayNotHasKey('driver_id', $body['data']);
        }

        $this->assertSame(['type' => 'user'], $deliveries->firstWhere('event_type', 'order.status_changed')->payload['data']['actor']);
        $this->assertEqualsCanonicalizing(['delivery_id', 'order_id'], array_keys($deliveries->firstWhere('event_type', 'delivery.assigned')->payload['data']));
    }

    #[Test]
    public function the_fields_sent_to_partners_are_the_ones_their_schemas_list(): void
    {
        // One schema per event type partners may subscribe to, and the envelope.
        $schemas = JsonSchema::partnerEvents();
        $expected = array_map(fn (string $type): string => "partner.{$type}.v1.schema.json", PartnerScopes::EVENT_TYPES);
        $expected[] = 'partner.envelope.v1.schema.json';
        sort($expected);
        $this->assertSame($expected, $schemas->names());

        foreach (PartnerScopes::EVENT_TYPES as $type) {
            $schema = $schemas->load("partner.{$type}.v1.schema.json");
            $listed = array_keys($schema['allOf'][1]['properties']['data']['properties']);
            $this->assertSame(PartnerScopes::PARTNER_FIELDS[$type], $listed, $type);
        }

        $this->assertArrayNotHasKey('request_id', $schemas->load('partner.envelope.v1.schema.json')['properties']);
    }

    #[Test]
    public function order_events_need_the_orders_scope(): void
    {
        // Review of PR #48: a menu-only partner receives no order events.
        $app = app(PartnerApps::class)->create([
            'name' => 'Menu board', 'scopes' => ['menu:read'], 'restaurant_ids' => [$this->mine->public_id],
        ], $this->admin);

        try {
            app(PartnerApps::class)->addEndpoint($app, 'https://hooks.partner.example/x', ['order.placed'], $this->admin);
            $this->fail('A menu-only partner subscribed to order events.');
        } catch (DomainException) {
            $this->assertSame(0, PartnerWebhookEndpoint::query()->count());
        }

        // An app whose scope was taken away after it subscribed gets nothing either.
        [$withOrders] = $this->endpoint(['order.placed']);
        app(PartnerApps::class)->update($withOrders, ['scopes' => ['menu:read']], $this->admin);
        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();

        $this->assertSame(0, PartnerWebhookDelivery::query()->count());
    }

    #[Test]
    public function a_switched_off_partner_app_gets_nothing_more_queued_or_retried(): void
    {
        // Review of PR #48.
        [$app] = $this->endpoint();
        Http::fake(['*' => Http::response('', 204)]);
        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();

        app(PartnerApps::class)->update($app, ['active' => false], $this->admin);
        app(WebhookSender::class)->sendDue();

        Http::assertNothingSent();
        $this->assertSame(PartnerWebhookDelivery::PENDING, PartnerWebhookDelivery::query()->sole()->status);
    }

    #[Test]
    public function a_scope_or_restaurant_taken_away_stops_what_is_queued_and_retrying(): void
    {
        // Review of PR #60: these were checked only when the event was fanned
        // out, so queued deliveries and retries went on for hours.
        [$app, $endpoint] = $this->endpoint();
        Http::fake(['*' => Http::response('', 500)]);
        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();
        app(WebhookSender::class)->sendDue();
        $retrying = PartnerWebhookDelivery::query()->sole();
        $this->assertSame(PartnerWebhookDelivery::FAILED, $retrying->status);
        $this->assertSame($this->mine->id, $retrying->restaurant_id);

        $this->placed(Order::factory()->create(['branch_id' => $this->myOrder->branch_id]));
        app(WebhookFanout::class)->run();
        $this->assertSame(1, PartnerWebhookDelivery::query()->where('status', PartnerWebhookDelivery::PENDING)->count());

        // The restaurant is taken off the app in the console: both are set aside at once.
        $other = Restaurant::factory()->create();
        app(PartnerApps::class)->update($app, ['restaurant_ids' => [$other->public_id]], $this->admin);

        foreach (PartnerWebhookDelivery::query()->get() as $delivery) {
            $this->assertSame(PartnerWebhookDelivery::DEAD, $delivery->status);
            $this->assertNull($delivery->next_attempt_at);
            $this->assertSame(__('Not sent: this partner app no longer has access to this restaurant.'), $delivery->last_error);
        }

        $this->travel(7)->hours();
        $this->assertSame(['sent' => 0, 'failed' => 0], app(WebhookSender::class)->sendDue());
        Http::assertSentCount(1);

        // Nor can an administrator send one again.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/partner-webhook-deliveries/{$retrying->public_id}/redeliver")
            ->assertStatus(422)->assertJsonPath('error.details.delivery.0', __('Not sent: this partner app no longer has access to this restaurant.'));
        $this->assertSame(1, $endpoint->fresh()->consecutive_failures);
    }

    #[Test]
    public function the_sender_checks_scope_and_restaurant_again_before_every_try(): void
    {
        // Review of PR #60: whatever changed the app since the fan-out, the
        // sender sends only what the app may still receive.
        [$app, $endpoint] = $this->endpoint();
        $this->placed($this->myOrder);
        $this->placed(Order::factory()->create(['branch_id' => $this->myOrder->branch_id]));
        app(WebhookFanout::class)->run();
        [$first, $second] = PartnerWebhookDelivery::query()->orderBy('id')->get()->all();
        Http::fake(['*' => Http::response('', 204)]);

        // The scope goes, behind the console's back.
        PartnerApp::query()->whereKey($app->id)->update(['scopes' => json_encode(['menu:read'])]);
        PartnerWebhookDelivery::query()->whereKey($second->id)->update(['status' => PartnerWebhookDelivery::FAILED]);

        $this->assertSame(['sent' => 0, 'failed' => 0], app(WebhookSender::class)->sendDue());
        Http::assertNothingSent();
        foreach ([$first, $second] as $delivery) {
            $this->assertSame(PartnerWebhookDelivery::DEAD, $delivery->fresh()->status);
            $this->assertSame(__('Not sent: this partner app no longer has the scope this event needs.'), $delivery->fresh()->last_error);
        }
        // Set aside, not failed: the endpoint is not blamed for it.
        $this->assertSame(0, $endpoint->fresh()->consecutive_failures);

        // The scope is back; a new event is queued, then its restaurant goes.
        PartnerApp::query()->whereKey($app->id)->update(['scopes' => json_encode(['orders:read'])]);
        $this->placed(Order::factory()->create(['branch_id' => $this->myOrder->branch_id]));
        app(WebhookFanout::class)->run();
        $third = PartnerWebhookDelivery::query()->where('status', PartnerWebhookDelivery::PENDING)->sole();
        DB::table('partner_app_restaurants')->where('partner_app_id', $app->id)->update(['restaurant_id' => Restaurant::factory()->create()->id]);

        app(WebhookSender::class)->sendDue();

        Http::assertNothingSent();
        $this->assertSame(PartnerWebhookDelivery::DEAD, $third->fresh()->status);
        $this->assertSame(__('Not sent: this partner app no longer has access to this restaurant.'), $third->fresh()->last_error);

        // A platform-wide app may see every restaurant.
        PartnerApp::query()->whereKey($app->id)->update(['platform_wide' => true]);
        app(PartnerApps::class)->redeliver($third->fresh(), $this->admin);
        $this->assertSame(['sent' => 1, 'failed' => 0], app(WebhookSender::class)->sendDue());
    }

    #[Test]
    public function two_workers_never_send_the_same_delivery(): void
    {
        // Review of PR #48: a batch used to be leased for 30 s while it was
        // sent one by one; a second worker then sent the rest again.
        $this->endpoint();
        foreach (range(1, 3) as $n) {
            $this->placed(Order::factory()->create(['branch_id' => $this->myOrder->branch_id]));
        }
        app(WebhookFanout::class)->run();

        $sends = [];
        $nested = false;
        Http::fake(function (HttpRequest $request) use (&$sends, &$nested) {
            $sends[] = $request->header('TastyLife-Delivery-Id')[0];

            // The first request is slow; meanwhile the other worker runs.
            if (! $nested) {
                $nested = true;
                $this->travel(31)->seconds();
                app(WebhookSender::class)->sendDue();
            }

            return Http::response('', 204);
        });

        app(WebhookSender::class)->sendDue();

        $this->assertCount(3, $sends);
        $this->assertSame(3, count(array_unique($sends)));
        $this->assertSame(3, PartnerWebhookDelivery::query()->where('status', PartnerWebhookDelivery::SUCCEEDED)->where('attempts', 1)->count());
    }

    #[Test]
    public function a_slow_name_lookup_never_lets_a_second_worker_send_the_same_delivery(): void
    {
        // Code review of hagob-code, finding 4: the lease was taken before
        // the name lookups, which the partner's name servers can make slow.
        // It ran out, the other worker claimed and sent the wave, and the
        // first worker sent it again.
        $this->endpoint(['order.placed']);
        $this->dns['slow.partner.example'] = ['93.184.216.36'];
        $app = app(PartnerApps::class)->create(['name' => 'Slow DNS', 'scopes' => ['orders:read'], 'restaurant_ids' => [$this->mine->public_id]], $this->admin);
        app(PartnerApps::class)->addEndpoint($app, 'https://slow.partner.example/x', ['order.placed'], $this->admin);
        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();
        $this->assertSame(2, PartnerWebhookDelivery::query()->count());

        $test = $this;
        $slowOnce = true;
        $this->app->instance(HostResolver::class, new class($test, $slowOnce) implements HostResolver
        {
            public function __construct(private readonly PartnerWebhooksTest $test, private bool &$slowOnce) {}

            public function resolve(string $host): array
            {
                if ($host === 'slow.partner.example' && $this->slowOnce) {
                    // The lookup outlasts every lease in the wave; meanwhile
                    // the other worker runs.
                    $this->slowOnce = false;
                    $this->test->travel(WebhookSender::leaseSeconds() + 5)->seconds();
                    app(WebhookSender::class)->sendDue();
                }

                return $this->test->lookup($host);
            }
        });

        $sends = [];
        Http::fake(function (HttpRequest $request) use (&$sends) {
            $sends[] = $request->header('TastyLife-Delivery-Id')[0];

            return Http::response('', 204);
        });

        app(WebhookSender::class)->sendDue();

        // Each delivery once: the second worker sent both, the first none.
        $this->assertCount(2, $sends);
        $this->assertSame(2, count(array_unique($sends)));
        $this->assertSame(2, PartnerWebhookDelivery::query()->where('status', PartnerWebhookDelivery::SUCCEEDED)->where('attempts', 1)->count());
    }

    #[Test]
    public function an_endpoint_another_worker_is_sending_to_is_left_to_it(): void
    {
        // Code review of hagob-code, finding 4: each worker kept only its own
        // waves apart, so the container and the scheduler's worker could
        // send to one address at once (docs/api/partner.md promises not).
        [, $busy] = $this->endpoint(['order.placed']);
        $this->dns['free.partner.example'] = ['93.184.216.35'];
        $other = app(PartnerApps::class)->create(['name' => 'Free', 'scopes' => ['orders:read'], 'restaurant_ids' => [$this->mine->public_id]], $this->admin);
        app(PartnerApps::class)->addEndpoint($other, 'https://free.partner.example/x', ['order.placed'], $this->admin);
        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();

        // The other worker: its own database session, holding the endpoint.
        config(['database.connections.other_worker' => config('database.connections.'.config('database.default'))]);
        $otherWorker = DB::connection('other_worker');
        $otherWorker->selectOne('select pg_advisory_lock(?, ?)', [WebhookSender::ENDPOINT_LOCK_NAMESPACE, $busy->id]);

        try {
            Http::fake(['*' => Http::response('', 204)]);

            $this->assertSame(['sent' => 1, 'failed' => 0], app(WebhookSender::class)->sendDue());
            Http::assertSentCount(1);
            Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'hooks.partner.example'));
            $waiting = PartnerWebhookDelivery::query()->where('partner_webhook_endpoint_id', $busy->id)->sole();
            $this->assertSame(PartnerWebhookDelivery::PENDING, $waiting->status);
            $this->assertSame(0, $waiting->attempts);
        } finally {
            $otherWorker->selectOne('select pg_advisory_unlock(?, ?)', [WebhookSender::ENDPOINT_LOCK_NAMESPACE, $busy->id]);
        }

        // Once it lets go, this worker sends it, and holds no lock after.
        $this->assertSame(['sent' => 1, 'failed' => 0], app(WebhookSender::class)->sendDue());
        $this->assertTrue((bool) $otherWorker->selectOne('select pg_try_advisory_lock(?, ?) as ok', [WebhookSender::ENDPOINT_LOCK_NAMESPACE, $busy->id])->ok);
        $otherWorker->selectOne('select pg_advisory_unlock(?, ?)', [WebhookSender::ENDPOINT_LOCK_NAMESPACE, $busy->id]);
        $otherWorker->disconnect();
    }

    #[Test]
    public function a_failing_partner_does_not_hold_up_the_others(): void
    {
        // Review of PR #48: after a failure an endpoint waits for the next round.
        [, $slow] = $this->endpoint();
        $this->dns['fine.partner.example'] = ['93.184.216.35'];
        $other = app(PartnerApps::class)->create(['name' => 'Other', 'scopes' => ['orders:read'], 'restaurant_ids' => [$this->mine->public_id]], $this->admin);
        app(PartnerApps::class)->addEndpoint($other, 'https://fine.partner.example/x', ['order.placed'], $this->admin);
        foreach (range(1, 4) as $n) {
            $this->placed(Order::factory()->create(['branch_id' => $this->myOrder->branch_id]));
        }
        app(WebhookFanout::class)->run();

        Http::fake([
            'hooks.partner.example/*' => Http::response('', 500),
            'fine.partner.example/*' => Http::response('', 204),
        ]);

        $round = app(WebhookSender::class)->sendDue();

        $this->assertSame(['sent' => 4, 'failed' => 1], $round);
        $this->assertSame(1, $slow->fresh()->consecutive_failures);
    }

    #[Test]
    public function several_partners_are_sent_to_at_once_but_never_one_endpoint_twice_at_once(): void
    {
        // NF-157: one request at a time made a round as long as all its answers together.
        $this->endpoint(['order.placed']);
        foreach (['two', 'three'] as $name) {
            $this->dns["{$name}.partner.example"] = ['93.184.216.35'];
            $app = app(PartnerApps::class)->create(['name' => $name, 'scopes' => ['orders:read'], 'restaurant_ids' => [$this->mine->public_id]], $this->admin);
            app(PartnerApps::class)->addEndpoint($app, "https://{$name}.partner.example/x", ['order.placed'], $this->admin);
        }
        $this->placed($this->myOrder);
        $this->placed(Order::factory()->create(['branch_id' => $this->myOrder->branch_id]));
        app(WebhookFanout::class)->run();

        // Leased while each request goes out: in flight, and to how many endpoints.
        $inFlight = [];
        Http::fake(function () use (&$inFlight) {
            $leased = PartnerWebhookDelivery::query()
                ->whereIn('status', [PartnerWebhookDelivery::PENDING, PartnerWebhookDelivery::FAILED])
                ->where('next_attempt_at', '>', now()->addSeconds(30));
            $inFlight[] = [(clone $leased)->count(), (clone $leased)->distinct()->count('partner_webhook_endpoint_id')];

            return Http::response('', 204);
        });

        $this->assertSame(['sent' => 6, 'failed' => 0], app(WebhookSender::class)->sendDue());
        $this->assertSame(array_fill(0, 6, [3, 3]), $inFlight);

        // Bounded by the setting: one at a time when it says one.
        config(['partners.webhooks.concurrency' => 1]);
        $this->placed(Order::factory()->create(['branch_id' => $this->myOrder->branch_id]));
        app(WebhookFanout::class)->run();
        $inFlight = [];

        $this->assertSame(['sent' => 3, 'failed' => 0], app(WebhookSender::class)->sendDue());
        $this->assertSame(array_fill(0, 3, [1, 1]), $inFlight);
    }

    #[Test]
    public function webhooks_never_go_through_a_proxy(): void
    {
        // Review of PR #48: a proxy would resolve the name itself and undo the pinned address.
        $this->endpoint();
        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();
        $options = null;
        Http::fake(function (HttpRequest $request, array $given) use (&$options) {
            $options = $given;

            return Http::response('', 204);
        });

        app(WebhookSender::class)->sendDue();

        $this->assertSame('', $options['proxy'] ?? null);
        $this->assertArrayHasKey(CURLOPT_RESOLVE, $options['curl'] ?? []);
    }

    #[Test]
    public function an_endpoint_gets_only_the_event_types_it_chose(): void
    {
        $this->endpoint(['order.status_changed']);
        $this->placed($this->myOrder);

        app(WebhookFanout::class)->run();

        $this->assertSame(0, PartnerWebhookDelivery::query()->count());
    }

    #[Test]
    public function a_failure_is_retried_later_and_repeated_failures_switch_the_endpoint_off(): void
    {
        config(['partners.webhooks.disable_after_failures' => 2, 'partners.webhooks.max_attempts' => 3]);
        [, $endpoint] = $this->endpoint();
        Http::fake(['*' => Http::response('nope', 500)]);

        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();
        app(WebhookSender::class)->sendDue();

        $delivery = PartnerWebhookDelivery::query()->sole();
        $this->assertSame(PartnerWebhookDelivery::FAILED, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(500, $delivery->last_status_code);
        $this->assertEqualsWithDelta(now()->addSeconds(30)->getTimestamp(), $delivery->next_attempt_at->getTimestamp(), 2);

        // Not due yet: nothing sent.
        $this->assertSame(['sent' => 0, 'failed' => 0], app(WebhookSender::class)->sendDue());

        // Later, it fails again: the second in a row switches the endpoint off.
        $this->travel(31)->seconds();
        app(WebhookSender::class)->sendDue();

        $endpoint->refresh();
        $this->assertNotNull($endpoint->disabled_at);
        $this->assertStringContainsString('2', (string) $endpoint->disabled_reason);
        $this->assertSame(PartnerWebhookDelivery::FAILED, $delivery->fresh()->status);

        // Switched off: nothing more is sent, until an administrator switches it back on.
        $this->travel(10)->minutes();
        $this->assertSame(['sent' => 0, 'failed' => 0], app(WebhookSender::class)->sendDue());

        app(PartnerApps::class)->updateEndpoint($endpoint, ['active' => true], $this->admin);
        $this->assertSame(0, $endpoint->fresh()->consecutive_failures);
        app(WebhookSender::class)->sendDue();

        // The third try was the last.
        $this->assertSame(PartnerWebhookDelivery::DEAD, $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->next_attempt_at);
    }

    #[Test]
    public function a_name_that_now_points_inside_is_refused_without_a_request(): void
    {
        $this->endpoint();
        Http::fake();
        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();

        // DNS rebinding: the name resolved publicly when saved, privately now.
        $this->dns['hooks.partner.example'] = ['169.254.169.254'];
        app(WebhookSender::class)->sendDue();

        Http::assertNothingSent();
        $delivery = PartnerWebhookDelivery::query()->sole();
        $this->assertSame(PartnerWebhookDelivery::FAILED, $delivery->status);
        $this->assertSame(__('A webhook address must be on the public internet.'), $delivery->last_error);
    }

    /** @return array<string, array{0: string}> */
    public static function privateAddresses(): array
    {
        return [
            'loopback' => ['127.0.0.1'],
            'private 10' => ['10.1.2.3'],
            'private 172' => ['172.20.0.5'],
            'private 192' => ['192.168.1.10'],
            'metadata' => ['169.254.169.254'],
            'carrier NAT' => ['100.64.0.1'],
            'unspecified' => ['0.0.0.0'],
            'IPv6 loopback' => ['::1'],
            'IPv6 unique local' => ['fd00:ec2::254'],
            'IPv6 link local' => ['fe80::1'],
            'IPv4 inside IPv6' => ['::ffff:127.0.0.1'],
            'multicast' => ['224.0.0.1'],
            // Review of PR #48: IPv6 forms that carry an IPv4 address, and site-local.
            'IPv4-compatible' => ['::7f00:1'],
            'IPv4-translated' => ['::ffff:0:7f00:1'],
            'NAT64 local use' => ['64:ff9b:1::7f00:1'],
            'NAT64 well known' => ['64:ff9b::a00:1'],
            'site local' => ['fec0::1'],
            '6to4' => ['2002:7f00:1::1'],
            'Teredo' => ['2001:0:7f00:1::1'],
        ];
    }

    #[Test]
    #[DataProvider('privateAddresses')]
    public function no_private_address_is_accepted(string $ip): void
    {
        $this->assertFalse(WebhookUrlGuard::isPublic($ip));
    }

    #[Test]
    public function public_addresses_are_accepted(): void
    {
        $this->assertTrue(WebhookUrlGuard::isPublic('93.184.216.34'));
        $this->assertTrue(WebhookUrlGuard::isPublic('2606:2800:220:1:248:1893:25c8:1946'));
    }

    #[Test]
    public function administrators_set_endpoints_https_and_public_only_and_see_the_log(): void
    {
        $app = app(PartnerApps::class)->create([
            'name' => 'Kitchen POS', 'scopes' => ['orders:read'], 'restaurant_ids' => [$this->mine->public_id],
        ], $this->admin);
        $base = "/api/v1/admin/partners/{$app->public_id}/webhooks";
        $this->dns['internal.partner.example'] = ['10.0.0.5'];

        $this->actingAs($this->admin)->postJson($base, ['url' => 'http://hooks.partner.example/x', 'event_types' => ['order.placed']])
            ->assertStatus(422);
        $this->actingAs($this->admin)->postJson($base, ['url' => 'https://internal.partner.example/x', 'event_types' => ['order.placed']])
            ->assertStatus(422)->assertJsonPath('error.details.url.0', 'A webhook address must be on the public internet.');
        $this->actingAs($this->admin)->postJson($base, ['url' => 'https://localhost/x', 'event_types' => ['order.placed']])
            ->assertStatus(422);
        $this->actingAs($this->admin)->postJson($base, ['url' => 'https://hooks.partner.example/x', 'event_types' => ['driver.kyc_status_changed']])
            ->assertStatus(422);

        $created = $this->actingAs($this->admin)->postJson($base, ['url' => 'https://hooks.partner.example/x', 'event_types' => ['order.placed']])
            ->assertCreated()->json('data');
        $this->assertStringStartsWith('whsec_', $created['secret']);

        // Stored encrypted, never shown again.
        $raw = DB::table('partner_webhook_endpoints')->value('secret');
        $this->assertNotSame($created['secret'], $raw);
        $this->assertArrayNotHasKey('secret', $this->actingAs($this->admin)->getJson('/api/v1/admin/partners')->json('data.apps.0.webhooks.0'));

        $rotated = $this->actingAs($this->admin)->postJson("{$base}/{$created['id']}/rotate-secret")->assertOk()->json('data.secret');
        $this->assertNotSame($created['secret'], $rotated);

        Http::fake(['*' => Http::response('', 500)]);
        $this->placed($this->myOrder);
        app(WebhookFanout::class)->run();
        app(WebhookSender::class)->sendDue();

        $log = $this->actingAs($this->admin)->getJson("{$base}/{$created['id']}/deliveries")
            ->assertOk()->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.last_status_code', 500)->json('data.0');

        $this->actingAs($this->admin)->postJson("/api/v1/admin/partner-webhook-deliveries/{$log['id']}/redeliver")
            ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.attempts', 0);

        $this->actingAs($this->admin)->deleteJson("{$base}/{$created['id']}")->assertOk();
        $this->assertSame(0, PartnerWebhookEndpoint::query()->count());
        unset($rotated);
    }

    #[Test]
    public function switching_webhooks_on_does_not_send_a_backlog_of_old_events(): void
    {
        // NF-158: the outbox keeps events for days; partners get the recent ones.
        config(['partners.webhooks.max_event_age_minutes' => 60]);
        $this->endpoint();
        $this->placed($this->myOrder);
        $this->travel(61)->minutes();
        $recent = Order::factory()->create(['branch_id' => $this->myOrder->branch_id]);
        $this->placed($recent);

        $this->assertSame(2, app(WebhookFanout::class)->run());

        $this->assertSame($recent->public_id, PartnerWebhookDelivery::query()->sole()->payload['data']['order_id']);
        // Both read: the old one is not left waiting, nor sent later.
        $this->assertSame(0, OutboxMessage::query()->whereNull('webhooks_at')->count());
        $this->assertSame(0, app(WebhookFanout::class)->run());
    }

    #[Test]
    public function the_outbox_keeps_what_webhooks_have_not_read_while_they_are_on(): void
    {
        // NF-158: the Kafka relay pruned published rows whether or not the
        // webhook reader had taken them.
        config(['services.kafka.brokers' => ['kafka:9092']]);
        $row = fn (?\DateTimeInterface $read): array => [
            'event_id' => (string) Str::uuid(), 'topic' => 'tastylife.orders', 'type' => 'order.placed',
            'partition_key' => (string) Str::uuid(), 'payload' => '{}', 'headers' => '{}', 'status' => OutboxMessage::PUBLISHED,
            'attempts' => 1, 'available_at' => now()->subDays(4), 'published_at' => now()->subDays(4),
            'created_at' => now()->subDays(4), 'webhooks_at' => $read,
        ];
        OutboxMessage::query()->insert([$row(null), $row(now()->subDays(4))]);

        $this->assertSame(1, app(OutboxRelay::class)->prune());
        $this->assertNull(OutboxMessage::query()->sole()->webhooks_at);

        // With webhooks off, nobody else waits for it.
        config(['partners.webhooks.enabled' => false]);
        $this->assertSame(1, app(OutboxRelay::class)->prune());
        $this->assertSame(0, OutboxMessage::query()->count());
    }

    #[Test]
    public function the_schedulers_safety_net_does_not_hold_up_the_other_tasks(): void
    {
        // NF-157: in the foreground, a round waiting on slow partners held
        // back the order cancellations and releases scheduled after it.
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'partners:webhooks'));

        $this->assertCount(1, $events);
        $this->assertTrue($events->sole()->runInBackground);
        $this->assertTrue($events->sole()->withoutOverlapping);
    }

    #[Test]
    public function the_worker_does_nothing_while_webhooks_are_off(): void
    {
        config(['partners.webhooks.enabled' => false]);
        $this->artisan('partners:webhooks', ['--once' => true])->assertSuccessful();

        // As a service it waits, idle, instead of exiting (Docker would start
        // it again and again); here until its time is up.
        $started = microtime(true);
        $this->artisan('partners:webhooks', ['--max-time' => 1])->assertSuccessful();
        $this->assertGreaterThanOrEqual(0.9, microtime(true) - $started);
        $this->assertSame(0, PartnerWebhookDelivery::query()->count());

        config(['partners.webhooks.enabled' => true]);
        $this->endpoint();
        $this->placed($this->myOrder);
        Http::fake(['*' => Http::response('', 200)]);

        $this->artisan('partners:webhooks', ['--once' => true])->assertSuccessful();

        $this->assertSame(PartnerWebhookDelivery::SUCCEEDED, PartnerWebhookDelivery::query()->sole()->status);
        $this->assertTrue(Str::isUuid(PartnerWebhookDelivery::query()->sole()->event_id));
    }
}
