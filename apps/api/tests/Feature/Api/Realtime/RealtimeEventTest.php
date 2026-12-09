<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Realtime;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Menus\Availability;
use App\Domain\Providers\RealtimeTransport;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RealtimeEvent;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RealtimeEventTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $rivalOwner;

    private Restaurant $burgerLab;

    private Branch $gombe;

    private Driver $driver;

    private Driver $otherDriver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));
        // The clock stands still here, so nothing would ever settle; the
        // settling window has its own tests (audit G-140).
        config(['realtime.poll_settle_seconds' => 0]);

        $this->burgerLab = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->gombe = Branch::factory()->create(['restaurant_id' => $this->burgerLab->id, 'name' => 'Gombe']);
        foreach (range(0, 6) as $d) {
            BranchHour::factory()->on($d, '08:00:00', '22:00:00')->create(['branch_id' => $this->gombe->id]);
        }

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::create(['restaurant_id' => $this->burgerLab->id, 'user_id' => $this->owner->id, 'role' => 'owner']);

        $rival = Restaurant::factory()->create(['name' => "Shawar'Mama"]);
        Branch::factory()->create(['restaurant_id' => $rival->id, 'name' => 'Bandal']);
        $this->rivalOwner = User::factory()->owner()->create();
        RestaurantUser::create(['restaurant_id' => $rival->id, 'user_id' => $this->rivalOwner->id, 'role' => 'owner']);

        $this->driver = Driver::factory()->readyInGombe()->create();
        $this->otherDriver = Driver::factory()->readyInGombe()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function poll(User $as, int $since = 0): array
    {
        return $this->actingAs($as)->getJson("/api/v1/events?since={$since}")->assertOk()->json('data');
    }

    private function assignedDelivery(?Driver $driver = null): Delivery
    {
        $driver ??= $this->driver;
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        return app(OfferAcceptance::class)->accept(
            $delivery->offers()->where('driver_id', $driver->id)->sole(), $driver
        );
    }

    // --- Delivery ------------------------------------------------------------

    #[Test]
    public function the_driver_offered_an_order_hears_about_it(): void
    {
        app(DispatchService::class)->dispatch(
            Order::factory()->ready()->create(['branch_id' => $this->gombe->id])
        );

        $offered = Driver::find(DispatchOffer::first()->driver_id);
        $events = $this->poll($offered->user)['events'];

        $this->assertSame(EventBus::OFFER_CREATED, $events[0]['type']);
        $this->assertNotNull($events[0]['payload']['expires_at']);
    }

    #[Test]
    public function a_pending_offer_is_not_announced_to_the_restaurant(): void
    {
        app(DispatchService::class)->dispatch(
            Order::factory()->ready()->create(['branch_id' => $this->gombe->id])
        );

        // Who was asked is not the restaurant's business until somebody
        // accepts - and it would name a driver they are not entitled to see.
        $types = collect($this->poll($this->owner)['events'])->pluck('type');
        $this->assertNotContains(EventBus::OFFER_CREATED, $types);
    }

    #[Test]
    public function assignment_reaches_the_driver_and_the_restaurant(): void
    {
        $delivery = $this->assignedDelivery();

        $this->assertContains(
            EventBus::DELIVERY_ASSIGNED,
            collect($this->poll($this->owner)['events'])->pluck('type')
        );

        $this->assertContains(
            EventBus::DELIVERY_ASSIGNED,
            collect($this->poll($this->driver->user)['events'])->pluck('type')
        );

        $this->assertNotNull($delivery->public_id);
    }

    #[Test]
    public function stage_changes_reach_the_restaurant(): void
    {
        $delivery = $this->assignedDelivery();
        $cursor = $this->poll($this->owner)['cursor'];

        $this->actingAs($this->driver->user)->postJson(
            "/api/v1/driver/delivery/{$delivery->public_id}/advance",
            ['to_stage' => DeliveryStage::ToRestaurant->value],
        )->assertOk();

        $events = $this->poll($this->owner, $cursor)['events'];

        $this->assertSame(EventBus::DELIVERY_STAGE_CHANGED, $events[0]['type']);
        $this->assertSame('toRestaurant', $events[0]['payload']['to']);
    }

    // --- Isolation ------------------------------------------------------------

    #[Test]
    public function one_restaurants_events_never_reach_another(): void
    {
        $this->assignedDelivery();

        $mine = $this->poll($this->owner)['events'];
        $theirs = $this->poll($this->rivalOwner)['events'];

        $this->assertNotEmpty($mine);
        $this->assertEmpty($theirs, 'A rival restaurant received events about Burger Lab.');
    }

    #[Test]
    public function one_drivers_events_never_reach_another(): void
    {
        $delivery = $this->assignedDelivery();

        $this->actingAs($this->driver->user)->postJson(
            "/api/v1/driver/delivery/{$delivery->public_id}/advance",
            ['to_stage' => DeliveryStage::ToRestaurant->value],
        )->assertOk();

        $others = $this->poll($this->otherDriver->user)['events'];

        // A driver learning the progress of deliveries that are not theirs is
        // a map of everyone else's work.
        $this->assertEmpty(
            collect($others)->where('type', EventBus::DELIVERY_STAGE_CHANGED)->all(),
            'A driver received stage events for a delivery that is not theirs.'
        );
    }

    #[Test]
    public function the_losing_driver_is_told_the_offer_is_gone(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        // A second open offer, as broadcast dispatch would produce.
        DispatchOffer::create([
            'delivery_id' => $delivery->id,
            'driver_id' => $this->otherDriver->id,
            'status' => 'offered',
            'rank' => 2,
            'expires_at' => now()->addSeconds(45),
            'offered_at' => now(),
        ]);

        $winner = Driver::find($delivery->offers()->where('rank', 1)->sole()->driver_id);
        $loser = $winner->id === $this->driver->id ? $this->otherDriver : $this->driver;

        app(OfferAcceptance::class)->accept($delivery->offers()->where('rank', 1)->sole(), $winner);

        // So the loser's phone stops counting down rather than waiting out a
        // deadline that no longer means anything.
        $this->assertContains(
            EventBus::OFFER_TAKEN,
            collect($this->poll($loser->user)['events'])->pluck('type')
        );
    }

    #[Test]
    public function a_client_cannot_ask_for_a_channel_it_is_not_entitled_to(): void
    {
        $this->assignedDelivery();

        // There is no channel parameter to abuse: audiences are computed from
        // the authenticated account on every request.
        $response = $this->actingAs($this->rivalOwner)->getJson(
            '/api/v1/events?since=0&audience_type=restaurant&audience_id='.$this->burgerLab->id
        )->assertOk();

        $this->assertEmpty($response->json('data.events'));
    }

    #[Test]
    public function an_unauthenticated_client_gets_nothing(): void
    {
        $this->assignedDelivery();

        $this->getJson('/api/v1/events')->assertStatus(401);
    }

    // --- Polling contract -----------------------------------------------------

    #[Test]
    public function the_cursor_advances_and_does_not_replay(): void
    {
        $this->assignedDelivery();

        $first = $this->poll($this->owner);
        $this->assertNotEmpty($first['events']);

        $second = $this->poll($this->owner, $first['cursor']);

        // Nothing new since, so nothing is re-delivered - a client that polls
        // in a loop does not reprocess the same assignment forever.
        $this->assertEmpty($second['events']);
        $this->assertSame($first['cursor'], $second['cursor']);
    }

    #[Test]
    public function a_reconnecting_client_receives_everything_it_missed(): void
    {
        $delivery = $this->assignedDelivery();
        $cursor = $this->poll($this->owner)['cursor'];

        // Three movements while the client is away.
        foreach (['toRestaurant', 'atRestaurant', 'pickedUp'] as $stage) {
            $this->actingAs($this->driver->user)->postJson(
                "/api/v1/driver/delivery/{$delivery->public_id}/advance", ['to_stage' => $stage]
            )->assertOk();
        }

        $missed = $this->poll($this->owner, $cursor)['events'];

        $this->assertSame(
            ['toRestaurant', 'atRestaurant', 'pickedUp'],
            collect($missed)->where('type', EventBus::DELIVERY_STAGE_CHANGED)->pluck('payload.to')->values()->all()
        );
    }

    #[Test]
    public function events_name_a_resource_rather_than_carrying_it(): void
    {
        $delivery = $this->assignedDelivery();
        $order = $delivery->order;

        $events = $this->poll($this->driver->user)['events'];
        $serialised = json_encode($events);

        /*
         * Notification, not state. If events carried the resource they would
         * become a second route to data the API otherwise scopes - and a
         * replayed event could leave a surface showing something that stopped
         * being true.
         */
        $this->assertStringNotContainsString($order->customer->name, $serialised);
        $this->assertStringNotContainsString($order->address->address, $serialised);
        $this->assertStringNotContainsString((string) $order->total_centimes, $serialised);
    }

    #[Test]
    public function the_server_states_the_polling_interval(): void
    {
        $response = $this->poll($this->owner);

        // Told by the server rather than hard-coded in three separate clients.
        $this->assertSame(3, $response['poll_after_seconds']);
        $this->assertArrayHasKey('has_more', $response);
    }

    #[Test]
    public function a_large_backlog_is_paged_rather_than_returned_whole(): void
    {
        $delivery = $this->assignedDelivery();

        for ($i = 0; $i < 12; $i++) {
            RealtimeEvent::create([
                'event_id' => (string) Str::uuid(),
                'type' => EventBus::ORDER_CHANGED,
                'audience_type' => 'restaurant',
                'audience_id' => $this->burgerLab->id,
                'payload' => ['order_id' => $delivery->order->public_id],
                'created_at' => now(),
            ]);
        }

        $page = $this->actingAs($this->owner)->getJson('/api/v1/events?since=0&limit=5')
            ->assertOk()->json('data');

        $this->assertCount(5, $page['events']);
        $this->assertTrue($page['has_more']);
    }

    // --- Other producers -------------------------------------------------------

    #[Test]
    public function an_availability_change_is_announced_to_the_restaurant(): void
    {
        $category = MenuCategory::factory()->create(['restaurant_id' => $this->burgerLab->id]);
        $item = MenuItem::factory()->create(['menu_category_id' => $category->id]);

        $this->actingAs($this->owner)->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$item->public_id}/availability",
            ['availability' => Availability::OutOfStockUntilOpen->value],
        )->assertOk();

        $this->assertContains(
            EventBus::RESTAURANT_AVAILABILITY_CHANGED,
            collect($this->poll($this->owner)['events'])->pluck('type')
        );

        $this->assertEmpty($this->poll($this->rivalOwner)['events']);
    }

    #[Test]
    public function an_order_stage_change_is_announced(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->gombe->id]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'accepted'])
            ->assertOk();

        $events = collect($this->poll($this->owner)['events'])->where('type', EventBus::ORDER_CHANGED);

        $this->assertNotEmpty($events);
        $this->assertSame('accepted', $events->first()['payload']['to']);
    }

    #[Test]
    public function a_redis_outage_does_not_fail_the_request_that_produced_the_event(): void
    {
        $this->app->instance(RealtimeTransport::class, new class implements RealtimeTransport
        {
            public function publish(string $channel, string $type, array $payload): void
            {
                throw new \RuntimeException('Redis is down');
            }

            public function isConfigured(): bool
            {
                return false;
            }

            public function name(): string
            {
                return 'broken';
            }
        });

        // Rebuild the bus so it takes the broken transport.
        $this->app->forgetInstance(EventBus::class);

        $order = Order::factory()->create(['branch_id' => $this->gombe->id]);

        // An order must not fail to move to Accepted because a notification
        // could not be pushed. The durable row is already written; the push is
        // a latency optimisation.
        $this->actingAs($this->owner)
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'accepted'])
            ->assertOk();

        $this->assertSame('accepted', $order->fresh()->status->value);
    }
}
