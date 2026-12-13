<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Application\Cities\CityDemand;
use App\Application\Cities\CityDirectory;
use App\Application\Customers\OrderPlacement;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Drivers\KycService;
use App\Application\Events\DomainEvents;
use App\Application\Events\OutboxRelay;
use App\Application\Orders\OrderStateMachine;
use App\Application\Payments\PaymentService;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Providers\EventPublisher;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BusyFeeRule;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\RealtimeEvent;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\JsonSchema;
use Tests\Support\RecordingEventPublisher;
use Tests\TestCase;

/**
 * The transactional outbox (audits G-87, G-181): domain events are written
 * with the change, and the relay publishes them at least once, in order per
 * key, with retries and a dead-letter state.
 */
final class OutboxTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private RecordingEventPublisher $kafka;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['events.outbox.enabled' => true]);

        $this->kafka = new RecordingEventPublisher;
        $this->app->instance(EventPublisher::class, $this->kafka);

        // Only the relay holding the lock gets rows (PR #50 review 5).
        OutboxRelay::claimLeadership();
    }

    protected function tearDown(): void
    {
        DB::select('select pg_advisory_unlock_all()');
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function placeOrder(): Order
    {
        Carbon::setTestNow(Carbon::parse('2026-09-29 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create();
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $branch->id]);
        }
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);
        $customer = Customer::factory()->create();
        $address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $customer->id]);

        return app(OrderPlacement::class)->place($customer, $branch, $address, [
            ['item_id' => $burger->public_id, 'quantity' => 2, 'modifier_ids' => []],
        ], 'outbox-key');
    }

    /** @return list<string> */
    private function recordedTypes(): array
    {
        return OutboxMessage::query()->orderBy('id')->pluck('type')->all();
    }

    #[Test]
    public function an_order_from_placement_to_delivery_records_every_event_in_order(): void
    {
        $order = $this->placeOrder();
        $kitchen = User::factory()->create();
        $orders = app(OrderStateMachine::class);

        $orders->transition($order, OrderStatus::Accepted, $kitchen);
        $orders->transition($order, OrderStatus::Preparing, $kitchen);
        $orders->transition($order, OrderStatus::Ready, $kitchen);

        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = app(DispatchService::class)->dispatch($order->fresh());
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $driver);

        $stages = app(DeliveryStateMachine::class);
        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp,
            DeliveryStage::ToCustomer, DeliveryStage::Arrived, DeliveryStage::Handover] as $stage) {
            $delivery = $stages->advance($delivery, $stage, $driver);
        }
        $stages->completeAfterHandover($delivery, $driver);

        $this->assertSame([
            'order.placed',
            'order.status_changed', // accepted
            'order.status_changed', // preparing
            'order.status_changed', // ready
            'delivery.created',
            'order.status_changed', // dispatched
            'delivery.assigned',
            'delivery.stage_changed', // toRestaurant
            'delivery.stage_changed', // atRestaurant
            'order.status_changed', // picked_up
            'delivery.stage_changed', // pickedUp
            'delivery.stage_changed', // toCustomer
            'delivery.stage_changed', // arrived
            'delivery.stage_changed', // handover
            'order.status_changed', // delivered
            'delivery.stage_changed', // delivered
        ], $this->recordedTypes());

        // Every one is keyed by the order, so one partition holds its story.
        $this->assertSame([$order->public_id], OutboxMessage::query()->distinct()->pluck('partition_key')->all());

        $topics = OutboxMessage::query()->pluck('topic', 'type')->all();
        $this->assertSame('tastylife.orders', $topics['order.placed']);
        $this->assertSame('tastylife.deliveries', $topics['delivery.assigned']);

        // And every one is in the format docs/events says (audit G-95).
        $schemas = JsonSchema::events();
        foreach (OutboxMessage::query()->orderBy('id')->get() as $row) {
            $payload = $row->payload;
            $this->assertSame([], $schemas->errors($payload['schema'].'.schema.json', $payload), $row->getAttribute('type'));
        }

        $statuses = OutboxMessage::query()->where('type', 'order.status_changed')->orderBy('id')->get()
            ->map(fn (OutboxMessage $m): string => $m->payload['data']['to'])->all();
        $this->assertSame(['accepted', 'preparing', 'ready', 'dispatched', 'picked_up', 'delivered'], $statuses);
    }

    #[Test]
    public function a_change_that_rolls_back_leaves_no_event(): void
    {
        $order = $this->placeOrder();
        $before = OutboxMessage::query()->count();

        try {
            DB::transaction(function () use ($order): void {
                app(OrderStateMachine::class)->transition($order, OrderStatus::Accepted, User::factory()->create());

                throw new RuntimeException('Something later in the same request failed.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);
        $this->assertSame($before, OutboxMessage::query()->count());
    }

    #[Test]
    public function cancellation_records_the_code_and_closes_the_delivery(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        Driver::factory()->readyInGombe()->create();
        app(DispatchService::class)->dispatch($order);

        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'No driver came');

        $cancelled = OutboxMessage::query()->where('type', 'order.status_changed')->sole();
        $this->assertSame('cancelled', $cancelled->payload['data']['to']);
        $this->assertSame('operations', $cancelled->payload['data']['cancellation_code']);
        $this->assertEquals(['type' => 'system', 'id' => null], $cancelled->payload['data']['actor']);

        $closed = OutboxMessage::query()->where('type', 'delivery.stage_changed')->sole();
        $this->assertSame('cancelled', $closed->payload['data']['to']);
    }

    #[Test]
    public function a_driver_approval_and_a_payment_are_announced(): void
    {
        $driver = Driver::factory()->create(['kyc_status' => KycStatus::Pending]);
        DriverDocument::create(['driver_id' => $driver->id, 'type' => 'id_card', 'file_path' => 'kyc/id.jpg', 'status' => 'pending', 'opened_at' => now()]);
        $admin = User::factory()->admin()->create();

        app(KycService::class)->decide($driver, KycStatus::Approved, $admin);

        $approved = OutboxMessage::query()->where('type', 'driver.kyc_status_changed')->sole();
        $this->assertSame('tastylife.drivers', $approved->getAttribute('topic'));
        $this->assertSame($driver->public_id, $approved->getAttribute('partition_key'));
        $this->assertEquals(['driver_id' => $driver->public_id, 'from' => 'pending', 'to' => 'approved', 'actor' => ['type' => 'user', 'id' => $admin->public_id]], $approved->payload['data']);
        $this->assertSame([], JsonSchema::events()->errors('driver.kyc_status_changed.v1.schema.json', $approved->payload));

        $user = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $user->id])->id,
            'branch_id' => Branch::factory()->create()->id,
            'status' => OrderStatus::Placed,
            'payment_method' => 'orange_money',
        ]);
        app(PaymentService::class)->start($order, $order->customer, PaymentMethod::OrangeMoney, '0890001234');

        $payments = OutboxMessage::query()->where('type', 'payment.status_changed')->orderBy('id')->get();
        $this->assertSame([null, 'pending'], $payments->map(fn (OutboxMessage $m) => $m->payload['data']['from'])->all());
        $this->assertSame(['pending', 'processing'], $payments->map(fn (OutboxMessage $m) => $m->payload['data']['to'])->all());
        $this->assertSame([$order->public_id], $payments->pluck('partition_key')->unique()->values()->all());
        foreach ($payments as $payment) {
            $this->assertSame([], JsonSchema::events()->errors('payment.status_changed.v1.schema.json', $payment->payload));
        }
    }

    #[Test]
    public function nothing_is_written_when_domain_events_are_off_and_the_realtime_feed_is_unchanged(): void
    {
        config(['events.outbox.enabled' => false]);

        $order = $this->placeOrder();
        app(OrderStateMachine::class)->transition($order, OrderStatus::Accepted, User::factory()->create());

        $this->assertSame(0, OutboxMessage::query()->count());
        // Placed and accepted, to the branch, restaurant and customer each.
        $this->assertSame(6, RealtimeEvent::query()->where('type', 'order.changed')
            ->where('payload->order_id', $order->public_id)->count());
    }

    #[Test]
    public function the_request_id_travels_with_the_event(): void
    {
        $this->getJson('/api/v1/health', ['X-Request-Id' => 'req-outbox-1']);
        $order = $this->placeOrder();

        $row = OutboxMessage::query()->where('type', 'order.placed')->sole();
        $this->assertSame($order->public_id, $row->payload['aggregate']['id']);
        $this->assertSame('req-outbox-1', $row->payload['request_id']);
        $this->assertSame('req-outbox-1', $row->headers['x-request-id']);
        $this->assertMatchesRegularExpression('/^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/', $row->headers['traceparent']);
        $this->assertSame('order.placed', $row->headers['event-type']);
    }

    #[Test]
    public function order_placed_carries_every_part_of_its_total(): void
    {
        // Tracker G-124: the busy-time fee is in total_centimes, so it is in the event too.
        BusyFeeRule::create([
            'name' => 'Always busy', 'demand_ratio_basis_points' => 1, 'demand_min_waiting' => 1,
            'surcharge_type' => BusyFeeRule::FIXED, 'surcharge_value' => 40000,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-09-29 09:00:00', 'UTC'));
        app(CityDemand::class)->record(app(CityDirectory::class)->defaultId(), 5, 0);

        $order = $this->placeOrder();
        $row = OutboxMessage::query()->where('type', 'order.placed')->sole();
        $data = $row->payload['data'];

        $this->assertSame(40000, $data['busy_fee_centimes']);
        $this->assertSame(
            $data['total_centimes'],
            $data['subtotal_centimes'] + $data['delivery_fee_centimes'] + $data['busy_fee_centimes']
                + $data['small_order_fee_centimes'] + ($data['tax_inclusive'] ? 0 : $data['tax_centimes']) - $data['discount_centimes'],
        );
        $this->assertSame((int) $order->total_centimes, $data['total_centimes']);
        $this->assertSame([], JsonSchema::events()->errors('order.placed.v1.schema.json', $row->payload));
    }

    // --- The relay -------------------------------------------------------------

    private function pending(string $key, string $type = 'order.status_changed', array $extra = []): OutboxMessage
    {
        $id = (string) Str::uuid();

        return OutboxMessage::query()->create($extra + [
            'event_id' => $id,
            'topic' => 'tastylife.orders',
            'type' => $type,
            'partition_key' => $key,
            'payload' => ['id' => $id, 'type' => $type],
            'headers' => ['x-request-id' => 'r-'.$key],
            'status' => OutboxMessage::PENDING,
            'attempts' => 0,
            'available_at' => now(),
            'created_at' => now(),
        ]);
    }

    /**
     * The tables locked or written, in order, while $work runs.
     *
     * @return list<string>
     */
    private function lockAndWriteSequence(\Closure $work): array
    {
        $seen = [];
        DB::listen(function (QueryExecuted $q) use (&$seen): void {
            $sql = strtolower($q->sql);
            if (preg_match('/^select .* from "(deliveries|orders|payments)".* for update/s', $sql, $m)
                || preg_match('/^insert into "(outbox_messages)"/', $sql, $m)) {
                $seen[] = $m[1];
            }
        });

        $work();

        return $seen;
    }

    #[Test]
    public function review_f8_a_delivery_stage_event_is_written_under_the_orders_lock(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $driver);

        // "On my way to the restaurant" does not move the order, and used to
        // lock only the delivery while the kitchen could write the order's
        // own events at the same moment.
        $seen = $this->lockAndWriteSequence(fn () => app(DeliveryStateMachine::class)->advance($delivery, DeliveryStage::ToRestaurant, $driver));

        $outbox = array_search('outbox_messages', $seen, true);
        $this->assertNotFalse($outbox);
        $this->assertContains('orders', array_slice($seen, 0, $outbox));
    }

    #[Test]
    public function review_f8_a_payment_event_takes_the_order_before_the_payment(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $user->id])->id,
            'branch_id' => Branch::factory()->create()->id,
            'payment_method' => 'orange_money',
        ]);

        // Pending -> processing, after the provider answered, runs in a
        // transaction of its own.
        $seen = $this->lockAndWriteSequence(fn () => app(PaymentService::class)->start($order, $order->customer, PaymentMethod::OrangeMoney, '0890001234'));

        $lastOutbox = (int) array_key_last(array_filter($seen, fn (string $t): bool => $t === 'outbox_messages'));
        $paymentLock = (int) array_key_last(array_filter(array_slice($seen, 0, $lastOutbox, true), fn (string $t): bool => $t === 'payments'));

        // In the move's own transaction the order is locked just before the
        // payment, as everywhere else.
        $this->assertSame('orders', $seen[$paymentLock - 1] ?? null, implode(' > ', $seen));
    }

    /** A second database session, standing in for a standby relay. */
    private function standby(): Connection
    {
        config(['database.connections.outbox_standby' => config('database.connections.'.config('database.default'))]);

        return DB::connection('outbox_standby');
    }

    private function releaseStandby(): void
    {
        $this->standby()->select('select pg_advisory_unlock_all()');
        DB::purge('outbox_standby');
    }

    #[Test]
    public function review_f7_a_relay_that_lost_its_lock_takes_it_back_or_stands_down(): void
    {
        DB::select('select pg_advisory_unlock_all()');
        try {
            $this->assertTrue(OutboxRelay::claimLeadership());
            $this->assertTrue(OutboxRelay::keepLeadership());

            // The session lost the lock (a reconnect) and nobody else has it:
            // taken back.
            OutboxRelay::releaseLeadership();
            $this->assertTrue(OutboxRelay::keepLeadership());

            // Lost again, and the standby took it meanwhile: stand down.
            OutboxRelay::releaseLeadership();
            $this->assertTrue((bool) $this->standby()->selectOne('select pg_try_advisory_lock(?) as ok', [OutboxRelay::LOCK_KEY])->ok);
            $this->assertFalse(OutboxRelay::keepLeadership());
        } finally {
            $this->releaseStandby();
            OutboxRelay::releaseLeadership();
        }
    }

    #[Test]
    public function review_f7_the_relay_stops_publishing_once_another_relay_holds_the_lock(): void
    {
        DB::select('select pg_advisory_unlock_all()');
        $this->pending('order-a');
        $this->pending('order-a');

        // During the first round the connection is lost and the standby
        // takes over.
        $this->kafka->failWhen = function (): ?string {
            if (count($this->kafka->published) === 0) {
                OutboxRelay::releaseLeadership();
                $this->standby()->select('select pg_try_advisory_lock(?)', [OutboxRelay::LOCK_KEY]);
            }

            return null;
        };

        try {
            $this->artisan('outbox:relay', ['--max-time' => 20])
                ->expectsOutputToContain('Another relay took over publishing')
                ->assertSuccessful();
        } finally {
            $this->releaseStandby();
            OutboxRelay::releaseLeadership();
        }

        // The second event is left for the relay that holds the lock.
        $this->assertCount(1, $this->kafka->published);
    }

    #[Test]
    public function pr50_review_5_a_session_without_the_lock_reads_no_rows_to_publish(): void
    {
        $this->pending('order-a');

        // A silent reconnect: the new session does not hold the lock, and a
        // standby has taken it.
        OutboxRelay::releaseLeadership();
        $this->standby()->select('select pg_try_advisory_lock(?)', [OutboxRelay::LOCK_KEY]);

        try {
            $this->assertSame(['published' => 0, 'failed' => 0, 'dead' => 0], app(OutboxRelay::class)->relayOnce());
            $this->assertSame([], $this->kafka->published);
        } finally {
            $this->releaseStandby();
        }
    }

    #[Test]
    public function the_relay_publishes_waiting_events_and_marks_them(): void
    {
        $a1 = $this->pending('order-a');
        $b1 = $this->pending('order-b');

        $result = app(OutboxRelay::class)->relayOnce();

        $this->assertSame(['published' => 2, 'failed' => 0, 'dead' => 0], $result);
        $this->assertSame(['order-a', 'order-b'], array_column($this->kafka->published, 'key'));
        $this->assertSame(['x-request-id' => 'r-order-a'], $this->kafka->published[0]['headers']);
        $this->assertSame(OutboxMessage::PUBLISHED, $a1->fresh()->getAttribute('status'));
        $this->assertNotNull($b1->fresh()->getAttribute('published_at'));

        // Nothing is sent twice by the relay itself.
        app(OutboxRelay::class)->relayOnce();
        $this->assertCount(2, $this->kafka->published);
    }

    #[Test]
    public function a_key_is_published_in_order_one_event_per_round(): void
    {
        $first = $this->pending('order-a');
        $second = $this->pending('order-a');
        $third = $this->pending('order-a');

        $relay = app(OutboxRelay::class);
        $relay->relayOnce();
        $relay->relayOnce();
        $relay->relayOnce();

        $this->assertSame(
            [$first->getAttribute('event_id'), $second->getAttribute('event_id'), $third->getAttribute('event_id')],
            array_map(fn (array $m): string => json_decode($m['value'], true)['id'], $this->kafka->published),
        );
    }

    #[Test]
    public function a_failed_event_holds_back_its_own_key_but_not_others(): void
    {
        $a1 = $this->pending('order-a');
        $a2 = $this->pending('order-a');
        $b1 = $this->pending('order-b');
        $this->kafka->failWhen = fn (array $m): ?string => json_decode($m['value'], true)['id'] === $a1->getAttribute('event_id') ? 'Broker: Message size too large' : null;

        $relay = app(OutboxRelay::class);
        $this->assertSame(['published' => 1, 'failed' => 1, 'dead' => 0], $relay->relayOnce());

        $a1->refresh();
        $this->assertSame(1, $a1->getAttribute('attempts'));
        $this->assertSame('Broker: Message size too large', $a1->getAttribute('last_error'));
        $this->assertTrue($a1->getAttribute('available_at')->isAfter(now()));

        // While a1 waits for its retry, a2 must not overtake it.
        $this->assertSame(['published' => 0, 'failed' => 0, 'dead' => 0], $relay->relayOnce());
        $this->assertSame(OutboxMessage::PENDING, $a2->fresh()->getAttribute('status'));

        // Once a1 goes through, a2 follows.
        $this->kafka->failWhen = null;
        Carbon::setTestNow(now()->addMinutes(10));
        $relay->relayOnce();
        $relay->relayOnce();

        $this->assertSame(['order-b', 'order-a', 'order-a'], array_column($this->kafka->published, 'key'));
        $this->assertSame(
            [$a1->getAttribute('event_id'), $a2->getAttribute('event_id')],
            array_values(array_map(fn (array $m): string => json_decode($m['value'], true)['id'], array_slice($this->kafka->published, 1))),
        );
        $this->assertSame(OutboxMessage::PUBLISHED, $b1->fresh()->getAttribute('status'));
    }

    #[Test]
    public function retries_back_off_and_a_hopeless_event_is_set_aside_without_blocking_its_key(): void
    {
        config(['events.outbox.max_attempts' => 3, 'events.outbox.retry_base_seconds' => 2]);
        // Whole seconds: the column keeps no fractions.
        Carbon::setTestNow(now()->startOfSecond());
        $bad = $this->pending('order-a');
        $next = $this->pending('order-a');
        $this->kafka->failWhen = fn (array $m): ?string => json_decode($m['value'], true)['id'] === $bad->getAttribute('event_id') ? 'refused' : null;
        $relay = app(OutboxRelay::class);

        $waits = [];
        foreach (range(1, 3) as $_) {
            $relay->relayOnce();
            $waits[] = (int) round(now()->diffInSeconds($bad->fresh()->getAttribute('available_at')));
            Carbon::setTestNow(now()->addMinutes(10));
        }

        $this->assertSame([2, 4], array_slice($waits, 0, 2));
        $this->assertSame(OutboxMessage::DEAD, $bad->fresh()->getAttribute('status'));

        // The rest of the order's events go on.
        $relay->relayOnce();
        $this->assertSame(OutboxMessage::PUBLISHED, $next->fresh()->getAttribute('status'));
        $this->assertSame(['pending' => 0, 'oldest_pending_seconds' => 0, 'dead' => 1], OutboxRelay::backlog());

        // Sent again once the cause is fixed.
        $this->kafka->failWhen = null;
        $this->artisan('outbox:retry')->assertSuccessful();
        $relay->relayOnce();
        $this->assertSame(OutboxMessage::PUBLISHED, $bad->fresh()->getAttribute('status'));
    }

    #[Test]
    public function kafka_unreachable_means_every_event_in_the_round_is_retried(): void
    {
        $a = $this->pending('order-a');
        $b = $this->pending('order-b');
        $this->kafka->throw = new RuntimeException('Kafka did not confirm messages in time.');

        $this->assertSame(['published' => 0, 'failed' => 2, 'dead' => 0], app(OutboxRelay::class)->relayOnce());
        $this->assertSame(1, $a->fresh()->getAttribute('attempts'));
        $this->assertSame(OutboxMessage::PENDING, $b->fresh()->getAttribute('status'));
    }

    #[Test]
    public function old_published_events_are_pruned(): void
    {
        $old = $this->pending('order-a', extra: ['status' => OutboxMessage::PUBLISHED, 'published_at' => now()->subDays(5)]);
        $recent = $this->pending('order-b', extra: ['status' => OutboxMessage::PUBLISHED, 'published_at' => now()->subHour()]);
        $waiting = $this->pending('order-c', extra: ['created_at' => now()->subDays(5)]);

        $this->assertSame(1, app(OutboxRelay::class)->prune());
        $this->assertNull($old->fresh());
        $this->assertNotNull($recent->fresh());
        $this->assertNotNull($waiting->fresh());
    }

    #[Test]
    public function the_status_command_fails_when_events_wait_too_long(): void
    {
        $this->artisan('outbox:status')->assertSuccessful();

        $this->pending('order-a', extra: ['created_at' => now()->subMinutes(30)]);

        $this->artisan('outbox:status', ['--max-age' => 300])->assertFailed();
    }

    #[Test]
    public function a_dead_event_fails_the_status_but_not_the_relays_liveness_check(): void
    {
        $this->pending('order-a', extra: ['status' => OutboxMessage::DEAD]);

        // A person must look at it...
        $this->artisan('outbox:status')->assertFailed();
        // ...but restarting the relay would not help, so its liveness probe
        // (deploy/helm) judges only what is waiting.
        $this->artisan('outbox:status', ['--ignore-dead' => true])->assertSuccessful();

        $this->pending('order-b', extra: ['created_at' => now()->subMinutes(30)]);
        $this->artisan('outbox:status', ['--ignore-dead' => true, '--max-age' => 300])->assertFailed();
    }

    #[Test]
    public function the_metrics_endpoint_reports_the_outbox_backlog(): void
    {
        config(['monitoring.metrics_token' => 'scrape-secret']);
        $this->pending('order-a', extra: ['created_at' => now()->subMinutes(2)]);
        $this->pending('order-b');
        $this->pending('order-c', extra: ['status' => OutboxMessage::DEAD]);

        $body = (string) $this->withToken('scrape-secret')->get('/api/v1/system/metrics')->assertOk()->getContent();

        $this->assertStringContainsString("tastylife_outbox_pending 2\n", $body);
        $this->assertStringContainsString("tastylife_outbox_oldest_pending_seconds 120\n", $body);
        $this->assertStringContainsString("tastylife_outbox_dead 1\n", $body);
    }

    #[Test]
    public function the_relay_command_publishes_a_round_and_is_a_no_op_without_kafka(): void
    {
        $this->pending('order-a');

        $this->artisan('outbox:relay', ['--once' => true])->assertSuccessful();
        $this->assertCount(1, $this->kafka->published);

        config(['events.outbox.enabled' => false]);
        $this->artisan('outbox:relay', ['--once' => true])
            ->expectsOutputToContain('Domain events are off')
            ->assertSuccessful();
    }

    #[Test]
    public function only_one_relay_publishes_at_a_time(): void
    {
        DB::select('select pg_advisory_unlock_all()');
        $c = config('database.connections.pgsql');
        $other = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $c['host'], $c['port'], $c['database'], $c['username'], $c['password']), PGSQL_CONNECT_FORCE_NEW);

        try {
            $this->assertTrue(OutboxRelay::claimLeadership());
            $taken = pg_fetch_result(pg_query($other, 'select pg_try_advisory_lock('.OutboxRelay::LOCK_KEY.')'), 0, 0);
            $this->assertSame('f', $taken, 'A second relay must wait while the first holds the lock.');

            OutboxRelay::releaseLeadership();
            $taken = pg_fetch_result(pg_query($other, 'select pg_try_advisory_lock('.OutboxRelay::LOCK_KEY.')'), 0, 0);
            $this->assertSame('t', $taken);
        } finally {
            @pg_query($other, 'select pg_advisory_unlock_all()');
            @pg_close($other);
        }
    }

    #[Test]
    public function every_event_type_has_a_topic_and_a_schema(): void
    {
        foreach (array_keys(DomainEvents::TYPES) as $type) {
            $this->assertStringStartsWith('tastylife.', DomainEvents::topicFor($type));
            $this->assertContains("{$type}.v1.schema.json", JsonSchema::events()->names());
        }
    }
}
