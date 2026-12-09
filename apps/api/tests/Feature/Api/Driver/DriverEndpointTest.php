<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Driver;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Earnings\EarningsLedger;
use App\Application\Handover\HandoverService;
use App\Domain\Deliveries\DeliveryStage;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\DriverLocation;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Driver API over HTTP.
 *
 * Everything here goes through the real routes and middleware, because the
 * domain tests prove the rules and these prove the rules are actually reached.
 */
final class DriverEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->branch = Branch::factory()->create();
        $this->driver = Driver::factory()->readyInGombe()->create();
    }

    private function asDriver(?Driver $driver = null): self
    {
        $driver ??= $this->driver;
        $this->actingAs($driver->user);

        return $this;
    }

    private function readyOrder(): Order
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $category = MenuCategory::factory()->create(['restaurant_id' => $this->branch->restaurant_id]);
        $item = MenuItem::factory()->create(['menu_category_id' => $category->id, 'name' => 'Lab Classic']);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'unit_price_centimes' => $item->price_centimes,
            'quantity' => 2,
            'line_total_centimes' => $item->price_centimes * 2,
        ]);

        return $order->fresh();
    }

    // --- Authentication and scoping ----------------------------------------

    #[Test]
    public function every_driver_route_requires_authentication(): void
    {
        foreach ([
            ['get', '/api/v1/driver/profile'],
            ['get', '/api/v1/driver/offers'],
            ['get', '/api/v1/driver/delivery/current'],
            ['get', '/api/v1/driver/earnings'],
            ['get', '/api/v1/driver/deliveries'],
            ['post', '/api/v1/driver/availability'],
            ['post', '/api/v1/driver/location'],
        ] as [$method, $path]) {
            $this->{$method.'Json'}($path)
                ->assertStatus(401)
                ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        }
    }

    #[Test]
    public function a_non_driver_account_cannot_reach_the_driver_api(): void
    {
        $owner = User::factory()->owner()->create();

        // Authenticated, but has no driver record - so there is nothing for
        // the endpoint to act on and nothing it could be tricked into acting on.
        $this->actingAs($owner)->getJson('/api/v1/driver/profile')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    #[Test]
    public function a_suspended_driver_loses_access_mid_session(): void
    {
        $token = $this->driver->user->createToken('pixel-7')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/driver/profile')->assertOk();

        $this->driver->user->suspend('Under investigation');
        $this->forgetAuthenticatedUser();

        $this->withToken($token)->getJson('/api/v1/driver/profile')->assertStatus(401);
    }

    #[Test]
    public function signing_out_takes_the_driver_off_the_road(): void
    {
        $token = $this->driver->user->createToken('pixel-7')->plainTextToken;
        $this->assertTrue($this->driver->fresh()->isOnline());

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();

        // Audit NF-110: not left "online" for dispatch to keep offering.
        $this->assertFalse($this->driver->fresh()->isOnline());
    }

    #[Test]
    public function logging_out_revokes_the_token_for_the_driver_api(): void
    {
        $token = $this->driver->user->createToken('pixel-7')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->forgetAuthenticatedUser();

        $this->withToken($token)->getJson('/api/v1/driver/profile')->assertStatus(401);
    }

    // --- Profile, availability, location -----------------------------------

    #[Test]
    public function the_profile_reports_kyc_and_location_freshness(): void
    {
        $response = $this->asDriver()->getJson('/api/v1/driver/profile')->assertOk();

        $response->assertJsonPath('data.kyc.status', 'approved')
            ->assertJsonPath('data.kyc.permits_work', true)
            ->assertJsonPath('data.location.is_fresh', true)
            ->assertJsonPath('data.vehicle.type', 'moto');

        // The external identifier, never the row id.
        $this->assertSame($this->driver->public_id, $response->json('data.id'));
    }

    #[Test]
    public function a_driver_awaiting_kyc_cannot_go_online(): void
    {
        $pending = Driver::factory()->online()->withVehicle()->at(-4.3167, 15.3000)->create();
        $pending->forceFill(['availability' => 'offline'])->save();

        $response = $this->asDriver($pending->fresh())
            ->postJson('/api/v1/driver/availability', ['online' => true]);

        $response->assertStatus(403)->assertJsonPath('error.code', 'KYC_NOT_APPROVED');

        // Told why, in words meant for them - not the internal note an
        // administrator wrote.
        $this->assertStringContainsString('being checked', $response->json('error.message'));
        $this->assertSame('offline', $pending->fresh()->availability);
    }

    #[Test]
    public function going_online_and_offline_is_recorded(): void
    {
        $this->driver->forceFill(['availability' => 'offline', 'idle_since' => null])->save();

        $this->asDriver()->postJson('/api/v1/driver/availability', ['online' => true])
            ->assertOk()->assertJsonPath('data.is_online', true);

        $this->assertNotNull($this->driver->fresh()->idle_since);

        $this->asDriver()->postJson('/api/v1/driver/availability', ['online' => false])
            ->assertOk()->assertJsonPath('data.is_online', false);

        // Off shift, so out of the fairness queue.
        $this->assertNull($this->driver->fresh()->idle_since);
    }

    #[Test]
    public function the_server_derives_the_h3_cell_from_the_reported_position(): void
    {
        $response = $this->asDriver()->postJson('/api/v1/driver/location', [
            'lat' => -4.3220,
            'lng' => 15.3040,
            'accuracy_m' => 8,
            // A cell the client would love to choose for itself.
            'h3_cell' => '88838e32c9fffff',
        ])->assertOk();

        $stored = $this->driver->fresh()->currentLocation;

        // Derived from the coordinates, not taken from the body. A driver who
        // could declare their own cell could sit at home and be offered every
        // order in the city.
        $this->assertSame($stored->h3_cell, $response->json('data.h3_cell'));
        $this->assertNotSame('88838e32c9fffff', $stored->h3_cell);
    }

    #[Test]
    public function a_location_slightly_in_the_future_is_clamped_to_now(): void
    {
        $this->asDriver()->postJson('/api/v1/driver/location', [
            'lat' => -4.3167, 'lng' => 15.3000,
            'recorded_at' => now()->addSeconds(60)->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.accepted', true);

        // Otherwise a device could keep itself permanently "fresh" and stay
        // dispatchable long after its real position went stale.
        $this->assertTrue($this->driver->fresh()->currentLocation->recorded_at->lte(now()->addSecond()));
    }

    #[Test]
    public function a_location_far_in_the_future_is_refused_and_not_kept(): void
    {
        // Audit G-151.
        $before = DB::table('driver_location_history')->count();
        $position = $this->driver->fresh()->currentLocation;

        $this->asDriver()->postJson('/api/v1/driver/location', [
            'lat' => -4.3167, 'lng' => 15.3000,
            'recorded_at' => now()->addHours(6)->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.accepted', false)
            ->assertJsonPath('data.rejected_because', 'from_the_future');

        $this->assertEquals($position?->recorded_at, $this->driver->fresh()->currentLocation?->recorded_at);
        $this->assertSame($before, DB::table('driver_location_history')->count());
    }

    #[Test]
    public function a_mocked_vague_or_empty_first_fix_does_not_place_the_driver(): void
    {
        // Audit G-151: these needed an earlier position to be caught before.
        $this->driver->forceFill(['current_location_id' => null])->save();
        DB::table('driver_locations')->where('driver_id', $this->driver->id)->delete();
        foreach ([
            'mocked_location' => ['lat' => -4.3167, 'lng' => 15.3000, 'is_mocked' => true],
            'too_inaccurate' => ['lat' => -4.3167, 'lng' => 15.3000, 'accuracy_m' => 2000],
            'no_position' => ['lat' => 0, 'lng' => 0],
        ] as $reason => $fix) {
            $this->asDriver()->postJson('/api/v1/driver/location', $fix)
                ->assertOk()
                ->assertJsonPath('data.accepted', false)
                ->assertJsonPath('data.rejected_because', $reason);
        }

        $this->assertNull($this->driver->fresh()->current_location_id);

        $this->asDriver()->postJson('/api/v1/driver/location', ['lat' => -4.3167, 'lng' => 15.3000, 'accuracy_m' => 15, 'is_mocked' => false])
            ->assertOk()->assertJsonPath('data.accepted', true);

        // A mocked fix later on does not move them either.
        $this->asDriver()->postJson('/api/v1/driver/location', ['lat' => -4.3200, 'lng' => 15.3000, 'is_mocked' => true])
            ->assertOk()->assertJsonPath('data.rejected_because', 'mocked_location');
        $this->assertEqualsWithDelta(-4.3167, (float) $this->driver->fresh()->currentLocation->lat, 0.0001);
    }

    #[Test]
    public function a_vague_or_impossible_fix_does_not_move_the_driver(): void
    {
        // Audit G-151.
        $this->asDriver()->postJson('/api/v1/driver/location', [
            'lat' => -4.3167, 'lng' => 15.3000, 'accuracy_m' => 10,
        ])->assertOk()->assertJsonPath('data.accepted', true);

        $this->travel(5)->seconds();

        // Twenty kilometres in five seconds.
        $this->asDriver()->postJson('/api/v1/driver/location', [
            'lat' => -4.5000, 'lng' => 15.3000, 'accuracy_m' => 10,
        ])->assertOk()
            ->assertJsonPath('data.accepted', false)
            ->assertJsonPath('data.rejected_because', 'implausible_jump');

        // A fix two kilometres wide.
        $this->asDriver()->postJson('/api/v1/driver/location', [
            'lat' => -4.3170, 'lng' => 15.3002, 'accuracy_m' => 2000,
        ])->assertOk()->assertJsonPath('data.rejected_because', 'too_inaccurate');

        $current = $this->driver->fresh()->currentLocation;
        $this->assertEqualsWithDelta(-4.3167, (float) $current->lat, 0.0001);

        // An ordinary ride still moves them: 1.5 km in five minutes.
        $this->travel(5)->minutes();
        $this->asDriver()->postJson('/api/v1/driver/location', [
            'lat' => -4.3302, 'lng' => 15.3000, 'accuracy_m' => 10,
        ])->assertOk()->assertJsonPath('data.accepted', true);
    }

    #[Test]
    public function a_fix_hours_old_is_not_kept_and_a_driver_has_one_current_position(): void
    {
        // Audit NF-045: a fix older than every day's history escaped the limit.
        $before = DB::table('driver_location_history')->count();

        $this->asDriver()->postJson('/api/v1/driver/location', [
            'lat' => -4.3167, 'lng' => 15.3000,
            'recorded_at' => now()->subHours(3)->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.accepted', false)
            ->assertJsonPath('data.rejected_because', 'too_old');

        $this->assertSame($before, DB::table('driver_location_history')->count());

        // Audit NF-060: the database refuses a second current-position row.
        $this->expectException(QueryException::class);
        DriverLocation::create([
            'driver_id' => $this->driver->id, 'lat' => -4.3, 'lng' => 15.3,
            'h3_cell' => '88838e32c9fffff', 'recorded_at' => now(),
        ]);
    }

    #[Test]
    public function location_is_validated(): void
    {
        $this->asDriver()->postJson('/api/v1/driver/location', ['lat' => 900, 'lng' => 15.3])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['lat']]]);
    }

    // --- Offers -------------------------------------------------------------

    #[Test]
    public function there_is_no_endpoint_by_which_a_driver_creates_an_offer(): void
    {
        $paths = collect(Route::getRoutes())->map(fn ($r): string => $r->uri())
            ->filter(fn (string $u): bool => str_starts_with($u, 'api/v1/driver'));

        // The absence is the design. If dispatch could be triggered from the
        // handset, every ranking and eligibility rule above it would be
        // advisory.
        foreach ($paths as $uri) {
            $this->assertStringNotContainsString('dispatch', $uri);
            $this->assertStringNotContainsString('assign', $uri);
        }

        $this->postJson('/api/v1/driver/offers')->assertStatus(405);
        $this->postJson('/api/v1/driver/dispatch')->assertStatus(404);
    }

    #[Test]
    public function an_offer_carries_an_absolute_deadline_and_hides_the_customer(): void
    {
        $order = $this->readyOrder();
        app(DispatchService::class)->dispatch($order);

        $offer = $this->asDriver()->getJson('/api/v1/driver/offers')
            ->assertOk()->assertJsonCount(1, 'data')->json('data.0');

        $this->assertNotNull($offer['expires_at']);
        $this->assertEqualsWithDelta((int) config('dispatch.offer_ttl_seconds'), $offer['seconds_remaining'], 3);
        $this->assertSame($this->branch->name, $offer['pickup']['branch']);

        /*
         * The customer's exact address, name and phone are not in a pending
         * offer. Sending them would hand those details to every driver who was
         * merely asked - including everyone who declined.
         */
        $serialised = json_encode($offer);
        $this->assertStringNotContainsString($order->customer->name, $serialised);
        $this->assertStringNotContainsString($order->customer->phone, $serialised);
        $this->assertStringNotContainsString($order->address->address, $serialised);
    }

    #[Test]
    public function a_driver_cannot_see_or_accept_another_drivers_offer(): void
    {
        $other = Driver::factory()->readyInGombe()->create();
        app(DispatchService::class)->dispatch($this->readyOrder());

        $offer = $this->driver->fresh()->id === DispatchOffer::first()->driver_id
            ? DispatchOffer::first()
            : DispatchOffer::first();

        $loser = $offer->driver_id === $this->driver->id ? $other : $this->driver;

        $this->asDriver($loser)->getJson('/api/v1/driver/offers')
            ->assertOk()->assertJsonCount(0, 'data');

        // Not-found rather than forbidden, so offer ids cannot be probed.
        $this->asDriver($loser)
            ->postJson("/api/v1/driver/offers/{$offer->public_id}/accept")
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    #[Test]
    public function accepting_returns_the_delivery_and_releases_the_customer_details(): void
    {
        $order = $this->readyOrder();
        app(DispatchService::class)->dispatch($order);
        $offer = DispatchOffer::first();
        $driver = Driver::find($offer->driver_id);

        $response = $this->asDriver($driver)
            ->postJson("/api/v1/driver/offers/{$offer->public_id}/accept")
            ->assertOk();

        $response->assertJsonPath('data.stage', 'assigned')
            ->assertJsonPath('data.primary_action', 'Start heading to the restaurant')
            ->assertJsonPath('data.next_stage', 'toRestaurant');

        // Assigned, but not yet carrying the order - so still no address.
        $this->assertArrayNotHasKey('address', $response->json('data.dropoff'));
        $this->assertArrayHasKey('grid_distance', $response->json('data.dropoff'));
    }

    #[Test]
    public function accepting_an_expired_offer_is_refused_with_a_usable_code(): void
    {
        app(DispatchService::class)->dispatch($this->readyOrder());
        $offer = DispatchOffer::first();
        $offer->forceFill(['expires_at' => now()->subSecond()])->save();

        $this->asDriver(Driver::find($offer->driver_id))
            ->postJson("/api/v1/driver/offers/{$offer->public_id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'OFFER_EXPIRED');
    }

    #[Test]
    public function accepting_twice_with_the_same_idempotency_key_replays_the_response(): void
    {
        app(DispatchService::class)->dispatch($this->readyOrder());
        $offer = DispatchOffer::first();
        $driver = Driver::find($offer->driver_id);

        $headers = ['Idempotency-Key' => 'accept-once-abc'];

        $first = $this->asDriver($driver)
            ->postJson("/api/v1/driver/offers/{$offer->public_id}/accept", [], $headers)->assertOk();

        $second = $this->asDriver($driver)
            ->postJson("/api/v1/driver/offers/{$offer->public_id}/accept", [], $headers)->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $second->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame(1, Delivery::where('order_id', $offer->delivery->order_id)->count());
    }

    #[Test]
    public function reusing_an_idempotency_key_with_a_different_body_is_refused(): void
    {
        $delivery = $this->assignedDelivery();
        $headers = ['Idempotency-Key' => 'same-key-different-body'];
        $path = "/api/v1/driver/delivery/{$delivery->public_id}/advance";

        $this->asDriver()->postJson($path, ['to_stage' => 'toRestaurant'], $headers)->assertOk();

        /*
         * Same key, different instruction. That is a client bug rather than a
         * retry, and serving the first response would silently discard what
         * the caller actually asked for the second time - here, leaving the
         * driver marked as still travelling when they had reported arriving.
         */
        $this->asDriver()->postJson($path, ['to_stage' => 'atRestaurant'], $headers)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertSame(DeliveryStage::ToRestaurant, $delivery->fresh()->stage);
    }

    #[Test]
    public function a_retried_stage_change_replays_rather_than_repeating(): void
    {
        $delivery = $this->assignedDelivery();
        $headers = ['Idempotency-Key' => 'advance-once-xyz'];
        $path = "/api/v1/driver/delivery/{$delivery->public_id}/advance";

        $this->asDriver()->postJson($path, ['to_stage' => 'toRestaurant'], $headers)->assertOk();
        $this->asDriver()->postJson($path, ['to_stage' => 'toRestaurant'], $headers)
            ->assertOk()->assertHeader('Idempotent-Replay', 'true');

        // One real movement, one event.
        $this->assertSame(1, $delivery->events()->where('to_stage', 'toRestaurant')->count());
    }

    // --- Delivery -----------------------------------------------------------

    #[Test]
    public function the_current_endpoint_always_answers_with_a_server_supplied_state(): void
    {
        // Offline, no delivery: still a stage, not a 404. The app must never
        // have to invent what to show.
        $this->driver->forceFill(['availability' => 'offline'])->save();
        $this->asDriver()->getJson('/api/v1/driver/delivery/current')
            ->assertOk()->assertJsonPath('data.stage', 'offline')->assertJsonPath('data.delivery', null);

        $this->driver->forceFill(['availability' => 'online'])->save();
        $this->asDriver()->getJson('/api/v1/driver/delivery/current')
            ->assertOk()->assertJsonPath('data.stage', 'idle');
    }

    #[Test]
    public function a_driver_advances_one_stage_at_a_time_over_http(): void
    {
        $delivery = $this->assignedDelivery();

        foreach ([
            'toRestaurant' => 'atRestaurant',
            'atRestaurant' => 'pickedUp',
        ] as $to => $expectedNext) {
            $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", [
                'to_stage' => $to,
            ])->assertOk()->assertJsonPath('data.stage', $to)->assertJsonPath('data.next_stage', $expectedNext);
        }
    }

    #[Test]
    public function skipping_a_stage_over_http_returns_the_allowed_options(): void
    {
        $delivery = $this->assignedDelivery();

        $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", [
            'to_stage' => 'arrived',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION')
            ->assertJsonPath('error.details.allowed', ['toRestaurant']);
    }

    #[Test]
    public function a_driver_cannot_advance_to_delivered_directly(): void
    {
        $delivery = $this->assignedDelivery();

        // Not merely refused by the state machine - not even accepted by
        // validation, because completion is reachable only through a verified
        // handover code.
        $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", [
            'to_stage' => 'delivered',
        ])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    #[Test]
    public function a_driver_cannot_cancel_or_reassign_their_own_delivery(): void
    {
        $delivery = $this->assignedDelivery();

        foreach (['cancelled', 'reassigned'] as $administrative) {
            $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", [
                'to_stage' => $administrative,
            ])->assertStatus(422);
        }

        $this->assertSame(DeliveryStage::Assigned, $delivery->fresh()->stage);
    }

    #[Test]
    public function a_driver_cannot_advance_another_drivers_delivery(): void
    {
        $delivery = $this->assignedDelivery();
        $other = Driver::factory()->readyInGombe()->create();

        $this->asDriver($other)
            ->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", ['to_stage' => 'toRestaurant'])
            ->assertStatus(404);
    }

    #[Test]
    public function the_customer_address_appears_only_once_the_order_is_collected(): void
    {
        $delivery = $this->assignedDelivery();
        $order = $delivery->order;

        $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", ['to_stage' => 'toRestaurant']);
        $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", ['to_stage' => 'atRestaurant']);

        $beforePickup = $this->asDriver()->getJson('/api/v1/driver/delivery/current')->json('data.delivery');
        $this->assertStringNotContainsString($order->address->address, json_encode($beforePickup));

        $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", ['to_stage' => 'pickedUp']);

        $afterPickup = $this->asDriver()->getJson('/api/v1/driver/delivery/current')->json('data.delivery');
        $this->assertSame($order->address->address, $afterPickup['dropoff']['address']);
        $this->assertSame($order->customer->name, $afterPickup['dropoff']['name']);
    }

    #[Test]
    public function the_driver_goes_where_the_order_was_placed_for_even_if_the_address_changes(): void
    {
        $order = $this->readyOrder();
        $live = $order->address;

        // The copy taken when the order was placed.
        $order->forceFill(['address_snapshot' => [
            'address' => 'Avenue du Commerce 12', 'commune' => 'Gombe', 'neighbourhood' => 'Centre-ville',
            'instructions' => 'Blue gate', 'landmark' => null,
            'lat' => (float) $live->lat, 'lng' => (float) $live->lng,
        ]])->save();

        // The customer then edits and deletes their saved address (audit G-136).
        $live->forceFill(['address' => 'Somewhere else entirely'])->save();
        $live->delete();

        // Dispatch still works...
        app(DispatchService::class)->dispatch($order->fresh());
        $offer = DispatchOffer::where('driver_id', $this->driver->id)->firstOrFail();

        // ...the offer names the part of town, not "Home" (audit NF-103)...
        $offers = $this->asDriver()->getJson('/api/v1/driver/offers')->assertOk()->json('data');
        $this->assertSame('Centre-ville', $offers[0]['dropoff']['area']);

        $delivery = app(OfferAcceptance::class)->accept($offer, $this->driver);
        foreach (['toRestaurant', 'atRestaurant', 'pickedUp'] as $stage) {
            $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/advance", ['to_stage' => $stage])->assertOk();
        }

        // ...and the driver is sent to the address the order was placed for.
        $dropoff = $this->asDriver()->getJson('/api/v1/driver/delivery/current')->json('data.delivery.dropoff');
        $this->assertSame('Avenue du Commerce 12', $dropoff['address']);
        $this->assertSame('Blue gate', $dropoff['instructions']);
    }

    // --- Earnings -----------------------------------------------------------

    #[Test]
    public function earnings_are_scoped_to_the_requesting_driver(): void
    {
        $mine = $this->assignedDelivery();
        $other = Driver::factory()->readyInGombe()->create();

        DriverEarning::create([
            'driver_id' => $other->id,
            'delivery_id' => $mine->id,
            'amount_centimes' => 999000,
            'earned_at' => now(),
        ]);

        $this->asDriver()->getJson('/api/v1/driver/earnings')
            ->assertOk()
            ->assertJsonPath('data.total_centimes', 0)
            ->assertJsonPath('data.delivery_count', 0);
    }

    #[Test]
    public function earnings_are_totalled_per_currency_with_each_delivery_and_adjustment(): void
    {
        // RM-49. Francs and dollars used to be added into one figure labelled
        // francs, and bonuses or penalties were missing altogether.
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'UTC'));

        $this->deliveredFor(250000);
        $this->deliveredFor(300000);
        $this->deliveredFor(500, 'USD');

        $this->adjustmentFor($this->driver, 100000, 'bonus');
        $this->adjustmentFor($this->driver, -20000, 'penalty');
        // The same penalty carried from a negative statement to the next is
        // not new money: shown once, not twice.
        $this->adjustmentFor($this->driver, -20000, 'carried_forward');
        // Someone else's, and one from before the period: neither counts.
        $this->adjustmentFor(Driver::factory()->readyInGombe()->create(), 900000, 'bonus');
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $this->adjustmentFor($this->driver, 700000, 'correction');
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'UTC'));

        $response = $this->asDriver()->getJson('/api/v1/driver/earnings?period=today', ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.currency', 'CDF')
            ->assertJsonPath('data.total_centimes', 630000)
            ->assertJsonPath('data.delivery_count', 3)
            ->assertJsonPath('data.totals.0.currency', 'CDF')
            ->assertJsonPath('data.totals.0.earned_centimes', 550000)
            ->assertJsonPath('data.totals.0.adjustments_centimes', 80000)
            ->assertJsonPath('data.totals.0.delivery_count', 2)
            ->assertJsonPath('data.totals.1.currency', 'USD')
            ->assertJsonPath('data.totals.1.total_centimes', 500)
            ->assertJsonCount(2, 'data.totals')
            ->assertJsonCount(3, 'data.entries')
            ->assertJsonCount(2, 'data.adjustments');

        $entry = collect($response->json('data.entries'))->firstWhere('amount_centimes', 300000);
        $this->assertSame('CDF', $entry['currency']);
        $this->assertNotNull($entry['reference']);
        $this->assertSame($this->branch->restaurant->name, $entry['restaurant']);
        $base = (int) config('dispatch.payout.base_centimes');
        $this->assertSame($base, $entry['breakdown']['base_centimes']);
        $this->assertSame(300000 - $base, $entry['breakdown']['distance_centimes']);

        $this->assertEqualsCanonicalizing(['Bonus', 'Penalty'], array_column($response->json('data.adjustments'), 'reason_label'));

        // In the language the request asks for.
        $french = $this->asDriver()->getJson('/api/v1/driver/earnings?period=today', ['Accept-Language' => 'fr'])->json('data.adjustments');
        $this->assertEqualsCanonicalizing(['Prime', 'Pénalité'], array_column($french, 'reason_label'));

        // The delivery history says which currency each payout is in.
        $this->assertEqualsCanonicalizing(
            ['CDF', 'CDF', 'USD'],
            array_column($this->asDriver()->getJson('/api/v1/driver/deliveries')->json('data'), 'payout_currency'),
        );

        Carbon::setTestNow();
    }

    #[Test]
    public function an_empty_period_is_zero_francs_not_an_error(): void
    {
        $this->asDriver()->getJson('/api/v1/driver/earnings?period=week')
            ->assertOk()
            ->assertJsonPath('data.currency', 'CDF')
            ->assertJsonPath('data.total_centimes', 0)
            ->assertJsonPath('data.totals.0.total_centimes', 0)
            ->assertJsonPath('data.entries', [])
            ->assertJsonPath('data.adjustments', []);
    }

    #[Test]
    public function the_history_is_paginated_with_the_standard_meta(): void
    {
        $this->asDriver()->getJson('/api/v1/driver/deliveries?per_page=5')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['page', 'per_page', 'total', 'request_id']])
            ->assertJsonPath('meta.per_page', 5);
    }

    #[Test]
    public function a_driver_stuck_at_the_door_can_ask_operations_for_help(): void
    {
        // Audit NF-102.
        $delivery = $this->assignedDelivery();

        $this->asDriver()->postJson("/api/v1/driver/delivery/{$delivery->public_id}/help", [
            'reason' => 'Customer cannot find the code',
        ])->assertOk()->assertJsonStructure(['data' => ['help_requested_at', 'message']]);

        $this->assertNotNull($delivery->fresh()->help_requested_at);
        $this->assertTrue(AuditLog::where('action', 'delivery.help_requested')->exists());

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/deliveries?needs_help=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $delivery->public_id)
            ->assertJsonPath('data.0.help_reason', 'Customer cannot find the code');
    }

    #[Test]
    public function today_starts_at_midnight_in_kinshasa(): void
    {
        // Audit DA-13. 23:30 UTC is already the next day in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-09-21 23:30:00', 'UTC'));

        $this->asDriver()->getJson('/api/v1/driver/earnings?period=today')
            ->assertOk()
            ->assertJsonPath('data.since', '2026-09-21T23:00:00+00:00');

        $this->asDriver()->getJson('/api/v1/driver/earnings?period=month')
            ->assertOk()
            ->assertJsonPath('data.since', '2026-08-31T23:00:00+00:00');

        Carbon::setTestNow();
    }

    #[Test]
    public function a_driver_is_told_why_a_delivery_was_taken_away(): void
    {
        // Audit DA-08: the app used to go silently back to the home screen.
        $delivery = $this->assignedDelivery();
        $delivery->forceFill(['picked_up_at' => now()])->save();

        app(DeliveryStateMachine::class)->cancel($delivery->fresh(), User::factory()->admin()->create(), 'Customer unreachable, return the food');

        $this->asDriver()->getJson('/api/v1/driver/delivery/current')
            ->assertOk()
            ->assertJsonPath('data.delivery', null)
            ->assertJsonPath('data.ended.outcome', 'cancelled')
            ->assertJsonPath('data.ended.reason', 'Customer unreachable, return the food')
            ->assertJsonPath('data.ended.had_food', true);

        // Not for ever: after a quarter of an hour it is no longer news.
        $this->travel(16)->minutes();
        $this->asDriver()->getJson('/api/v1/driver/delivery/current')->assertJsonPath('data.ended', null);
    }

    // --- Actions the app sends after being offline (audit DA-17) ------------

    #[Test]
    public function a_handover_code_sent_twice_with_its_key_completes_the_delivery_once(): void
    {
        [$delivery, $code] = $this->arrivedDelivery();
        $path = "/api/v1/driver/delivery/{$delivery->public_id}/handover";
        $headers = ['Idempotency-Key' => 'handover-queued-1'];

        $first = $this->asDriver()->postJson($path, ['code' => $code], $headers)->assertOk();
        $second = $this->asDriver()->postJson($path, ['code' => $code], $headers)
            ->assertOk()->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame('delivered', $first->json('data.delivery.stage'));
        $this->assertEquals($first->json('data'), $second->json('data'));
        $this->assertSame(1, DriverEarning::where('delivery_id', $delivery->id)->count());
        $this->assertSame(1, $delivery->events()->where('to_stage', 'delivered')->count());
    }

    #[Test]
    public function a_wrong_code_sent_again_with_the_same_key_still_counts_as_a_try(): void
    {
        [$delivery, $code] = $this->arrivedDelivery();
        $wrong = $code === '0000' ? '1111' : '0000';
        $path = "/api/v1/driver/delivery/{$delivery->public_id}/handover";
        $headers = ['Idempotency-Key' => 'handover-queued-wrong'];
        $max = (int) config('handover.max_attempts');

        /*
         * A refusal is never stored against the key, so sending it again is
         * a real second try, not a replay of the first answer - otherwise a
         * key would be a way round the attempt limit.
         */
        $this->asDriver()->postJson($path, ['code' => $wrong], $headers)
            ->assertJsonPath('error.code', 'HANDOVER_CODE_INVALID')
            ->assertJsonPath('error.details.attempts_remaining', $max - 1)
            ->assertHeaderMissing('Idempotent-Replay');

        $this->asDriver()->postJson($path, ['code' => $wrong], $headers)
            ->assertJsonPath('error.code', 'HANDOVER_CODE_INVALID')
            ->assertJsonPath('error.details.attempts_remaining', $max - 2);

        // And the right code, under the same key, is then accepted.
        $this->asDriver()->postJson($path, ['code' => $code], ['Idempotency-Key' => 'handover-queued-right'])
            ->assertOk()->assertJsonPath('data.delivery.stage', 'delivered');
    }

    #[Test]
    public function a_help_request_sent_twice_with_its_key_alerts_operations_once(): void
    {
        $delivery = $this->assignedDelivery();
        $path = "/api/v1/driver/delivery/{$delivery->public_id}/help";
        $headers = ['Idempotency-Key' => 'help-queued-1'];

        $this->asDriver()->postJson($path, ['reason' => 'No answer at the gate'], $headers)->assertOk();
        $this->asDriver()->postJson($path, ['reason' => 'No answer at the gate'], $headers)
            ->assertOk()->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame(1, AuditLog::where('action', 'delivery.help_requested')->count());
    }

    #[Test]
    public function queued_stage_changes_sent_in_order_with_their_keys_move_the_delivery_once_each(): void
    {
        $delivery = $this->assignedDelivery();
        $path = "/api/v1/driver/delivery/{$delivery->public_id}/advance";

        // What the app sends when the signal returns: each step with the key
        // it was given when tapped, and the whole queue again if the first
        // answers were lost.
        foreach ([1, 2] as $round) {
            foreach (['toRestaurant', 'atRestaurant', 'pickedUp'] as $stage) {
                $this->asDriver()->postJson($path, ['to_stage' => $stage], ['Idempotency-Key' => "queued-{$stage}"])
                    ->assertOk()->assertJsonPath('data.stage', $stage);
            }
        }

        $this->assertSame(DeliveryStage::PickedUp, $delivery->fresh()->stage);
        foreach (['toRestaurant', 'atRestaurant', 'pickedUp'] as $stage) {
            $this->assertSame(1, $delivery->events()->where('to_stage', $stage)->count(), $stage);
        }
    }

    /** @return array{0: Delivery, 1: string} a delivery at the customer's door, and its code */
    private function arrivedDelivery(): array
    {
        $delivery = $this->assignedDelivery();
        $stages = app(DeliveryStateMachine::class);

        foreach ([
            DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp,
            DeliveryStage::ToCustomer, DeliveryStage::Arrived,
        ] as $stage) {
            $delivery = $stages->advance($delivery, $stage, $this->driver);
        }

        return [$delivery, app(HandoverService::class)->issue($delivery)];
    }

    /** A delivery this driver completed, with its earning recorded. */
    private function deliveredFor(int $payout, string $currency = 'CDF'): Delivery
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = Delivery::create([
            'order_id' => $order->id,
            'driver_id' => $this->driver->id,
            'stage' => 'delivered',
            'delivered_at' => now(),
            'branch_h3' => $this->branch->h3_cell,
            'customer_h3' => $order->address->h3_cell,
            'payout_centimes' => $payout,
            'payout_currency' => $currency,
        ]);
        app(EarningsLedger::class)->recordFor($delivery);

        return $delivery;
    }

    private function adjustmentFor(Driver $driver, int $amount, string $reason): void
    {
        SettlementAdjustment::create([
            'party_type' => 'driver',
            'driver_id' => $driver->id,
            'currency' => 'CDF',
            'amount_minor' => $amount,
            'reason_code' => $reason,
            'note' => 'Recorded by finance',
        ]);
    }

    private function assignedDelivery(): Delivery
    {
        $order = $this->readyOrder();
        app(DispatchService::class)->dispatch($order);
        $offer = DispatchOffer::where('driver_id', $this->driver->id)->firstOrFail();

        return app(OfferAcceptance::class)->accept($offer, $this->driver);
    }
}
