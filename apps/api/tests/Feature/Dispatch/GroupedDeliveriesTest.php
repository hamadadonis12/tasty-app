<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DeliveryGrouping;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\DriverEligibility;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Features\FeatureFlags;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\City;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Grouped deliveries (tracker G-124, #59): a driver on the way to a branch
 * is offered a second order from it, going the same way, and each order
 * keeps its own delivery.
 */
final class GroupedDeliveriesTest extends TestCase
{
    use RefreshDatabase;

    // East of the Gombe branch, about 2 km and 2.5 km away: the same way.
    private const EAST = [-4.3167, 15.3180];

    private const FURTHER_EAST = [-4.3170, 15.3230];

    // West: the other way.
    private const WEST = [-4.3167, 15.2820];

    private Branch $branch;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->branch = Branch::factory()->create();
        $this->driver = Driver::factory()->readyInGombe()->create();
    }

    /** @param  array{0: float, 1: float}  $to */
    private function order(array $to): Order
    {
        return Order::factory()->ready()->create([
            'branch_id' => $this->branch->id,
            'address_snapshot' => ['address' => 'Avenue', 'commune' => 'Gombe', 'lat' => $to[0], 'lng' => $to[1]],
        ]);
    }

    private function switchOn(): void
    {
        app(FeatureFlags::class)->overrideCity(
            DeliveryGrouping::FEATURE,
            (int) $this->branch->getAttribute('city_id'),
            'on',
            User::factory()->admin()->create(),
            'Pilot',
        );
    }

    /** The driver takes a first order; nobody else is around. */
    private function firstDelivery(): Delivery
    {
        $delivery = app(DispatchService::class)->dispatch($this->order(self::EAST));
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        return app(OfferAcceptance::class)->accept($offer, $this->driver);
    }

    #[Test]
    public function grouping_is_off_until_switched_on_for_the_city(): void
    {
        $this->firstDelivery();

        $second = app(DispatchService::class)->dispatch($this->order(self::FURTHER_EAST));

        $this->assertSame(0, DispatchOffer::where('delivery_id', $second->id)->count());
    }

    #[Test]
    public function a_second_order_going_the_same_way_is_offered_accepted_and_kept_apart(): void
    {
        $this->switchOn();
        $first = $this->firstDelivery();

        $second = app(DispatchService::class)->dispatch($this->order(self::FURTHER_EAST));
        $offer = DispatchOffer::where('delivery_id', $second->id)->sole();

        $this->assertSame($this->driver->id, $offer->driver_id);
        $this->assertSame($first->id, (int) $offer->getAttribute('grouped_with_delivery_id'));
        $this->assertLessThanOrEqual((int) config('dispatch.grouping.max_extra_minutes'), $offer->getAttribute('group_extra_minutes'));

        // The driver sees which order it joins.
        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/offers')
            ->assertOk()
            ->assertJsonPath('data.0.grouped_with.delivery_id', $first->public_id)
            ->assertJsonPath('data.0.grouped_with.order_reference', $first->order->reference);

        $accepted = app(OfferAcceptance::class)->accept($offer, $this->driver);

        $first->refresh();
        $this->assertSame($this->driver->id, $accepted->driver_id);
        $this->assertSame(2, (int) $accepted->getAttribute('driver_slot'));
        $this->assertNotNull($first->getAttribute('group_id'));
        $this->assertSame($first->getAttribute('group_id'), $accepted->getAttribute('group_id'));
        // Each order keeps its own delivery.
        $this->assertNotSame($first->order_id, $accepted->order_id);
        $this->assertSame(2, $this->driver->liveDeliveries()->count());

        // The app acts on the first, lists the second, and asks for no more offers.
        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/delivery/current')
            ->assertOk()
            ->assertJsonPath('data.delivery.id', $first->public_id)
            ->assertJsonPath('data.also_carrying.0.id', $accepted->public_id)
            ->assertJsonPath('data.grouped_offers_possible', false);

        // Once the first is collected, the second (still at the restaurant) comes first.
        $stages = app(DeliveryStateMachine::class);
        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp] as $stage) {
            $stages->advance($first->fresh(), $stage, $this->driver);
        }

        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/delivery/current')
            ->assertOk()
            ->assertJsonPath('data.delivery.id', $accepted->public_id)
            ->assertJsonPath('data.also_carrying.0.id', $first->public_id);

        // The console shows them together.
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/deliveries?grouped=1')
            ->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($admin)->getJson("/api/v1/admin/deliveries/{$accepted->public_id}")
            ->assertOk()->assertJsonPath('data.group.deliveries.0.id', $first->public_id);
        $this->actingAs($admin)->getJson('/api/v1/admin/dispatch/offers')
            ->assertOk()->assertJsonPath('data.0.grouped_with_reference', $first->order->reference);
    }

    #[Test]
    public function a_driver_waiting_for_a_second_order_is_told_offers_may_still_come(): void
    {
        $this->switchOn();
        $this->firstDelivery();

        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/delivery/current')
            ->assertOk()->assertJsonPath('data.grouped_offers_possible', true)->assertJsonPath('data.also_carrying', []);
    }

    #[Test]
    public function an_order_going_the_other_way_is_not_grouped(): void
    {
        $this->switchOn();
        $this->firstDelivery();

        $other = app(DispatchService::class)->dispatch($this->order(self::WEST));

        $this->assertSame(0, DispatchOffer::where('delivery_id', $other->id)->count());
    }

    #[Test]
    public function a_too_long_wait_for_the_first_customer_is_not_grouped(): void
    {
        $this->switchOn();
        config(['dispatch.grouping.max_extra_minutes' => 0, 'dispatch.grouping.handling_minutes' => 3]);
        $this->firstDelivery();

        $second = app(DispatchService::class)->dispatch($this->order(self::FURTHER_EAST));

        $this->assertSame(0, DispatchOffer::where('delivery_id', $second->id)->count());
    }

    #[Test]
    public function an_order_already_collected_takes_no_second_and_a_late_acceptance_is_refused(): void
    {
        $this->switchOn();
        $first = $this->firstDelivery();

        $second = app(DispatchService::class)->dispatch($this->order(self::FURTHER_EAST));
        $offer = DispatchOffer::where('delivery_id', $second->id)->sole();

        // The driver collects the first order while the offer is on screen.
        $stages = app(DeliveryStateMachine::class);
        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp] as $stage) {
            $stages->advance($first->fresh(), $stage, $this->driver);
        }

        try {
            app(OfferAcceptance::class)->accept($offer, $this->driver);
            $this->fail('A second order was added after the first was collected.');
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::OfferNoLongerEligible, $e->errorCode);
            $this->assertSame(DriverEligibility::GROUP, $e->details['reason']);
        }

        $third = app(DispatchService::class)->dispatch($this->order(self::FURTHER_EAST));
        $this->assertSame(0, DispatchOffer::where('delivery_id', $third->id)->count());
    }

    #[Test]
    public function a_driver_never_holds_more_than_two_deliveries_and_a_group_takes_no_third(): void
    {
        $this->switchOn();
        $first = $this->firstDelivery();
        $second = app(DispatchService::class)->dispatch($this->order(self::FURTHER_EAST));
        app(OfferAcceptance::class)->accept(DispatchOffer::where('delivery_id', $second->id)->sole(), $this->driver);

        // Grouped already: no third offer.
        $third = app(DispatchService::class)->dispatch($this->order(self::EAST));
        $this->assertSame(0, DispatchOffer::where('delivery_id', $third->id)->count());

        // And the database refuses a third however it is written.
        $this->expectException(QueryException::class);
        $third->forceFill(['driver_id' => $this->driver->id, 'stage' => DeliveryStage::Assigned, 'driver_slot' => 1])->save();
        unset($first);
    }

    #[Test]
    public function administrators_switch_a_feature_per_city(): void
    {
        $admin = User::factory()->admin()->create();
        $city = City::query()->findOrFail($this->branch->getAttribute('city_id'));

        $this->assertFalse(app(DeliveryGrouping::class)->enabledFor($this->branch));

        $this->actingAs($admin)->putJson("/api/v1/admin/features/grouped-deliveries/cities/{$city->getAttribute('public_id')}", [
            'override' => 'on', 'reason' => 'Pilot in Kinshasa',
        ])->assertOk()->assertJsonPath('data.name', 'grouped-deliveries');

        $this->assertTrue(app(DeliveryGrouping::class)->enabledFor($this->branch));

        $flag = collect($this->actingAs($admin)->getJson('/api/v1/admin/features')->assertOk()->json('data'))
            ->firstWhere('name', 'grouped-deliveries');
        $this->assertSame('on', collect($flag['cities'])->firstWhere('id', $city->getAttribute('public_id'))['override']);

        $this->actingAs($admin)->putJson("/api/v1/admin/features/grouped-deliveries/cities/{$city->getAttribute('public_id')}", [
            'override' => null, 'reason' => 'Pilot over',
        ])->assertOk();
        $this->assertFalse(app(DeliveryGrouping::class)->enabledFor($this->branch));
    }
}
