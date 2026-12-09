<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\DriverEligibility;
use App\Application\Dispatch\OfferAcceptance;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\Exceptions\DomainException;
use App\Jobs\SendPushNotification;
use App\Models\Branch;
use App\Models\DispatchAttempt;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class DispatchServiceTest extends TestCase
{
    use RefreshDatabase;

    private DispatchService $dispatch;

    private OfferAcceptance $acceptance;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->dispatch = app(DispatchService::class);
        $this->acceptance = app(OfferAcceptance::class);
        $this->branch = Branch::factory()->create(); // Gombe
    }

    private function order(): Order
    {
        return Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
    }

    #[Test]
    public function dispatching_creates_a_delivery_and_offers_it_to_the_nearest_driver(): void
    {
        $near = Driver::factory()->readyInGombe()->create();
        // ~600 m away, which at resolution 8 is one ring out.
        $further = Driver::factory()->approved()->online()->withVehicle()
            ->at(-4.3220, 15.3040)->create();

        $delivery = $this->dispatch->dispatch($this->order());

        $this->assertSame(DeliveryStage::OfferPending, $delivery->stage);
        $this->assertSame($this->branch->h3_cell, $delivery->branch_h3);

        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();
        $this->assertSame($near->id, $offer->driver_id);
        $this->assertNotSame($further->id, $offer->driver_id);
    }

    #[Test]
    public function the_offer_deadline_comes_from_the_backend(): void
    {
        Driver::factory()->readyInGombe()->create();

        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        // An absolute instant, not a duration. A duration would let a paused
        // app or a skewed phone clock quietly extend the offer.
        $expected = (int) config('dispatch.offer_ttl_seconds');
        $this->assertEqualsWithDelta($expected, $offer->secondsRemaining(), 2);
        $this->assertTrue($offer->expires_at->isFuture());
    }

    #[Test]
    public function the_offer_push_runs_out_when_the_offer_does(): void
    {
        // RM-47: a phone back in signal after the deadline is not rung.
        Queue::fake();
        Driver::factory()->readyInGombe()->create();

        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job): bool => $job->app === 'driver'
            && $job->data['type'] === 'offer.created'
            && $job->expiresAt === $offer->expires_at->toIso8601String());
    }

    #[Test]
    public function a_driver_beyond_the_maximum_ring_is_never_offered_the_order(): void
    {
        // Limete is 11 rings from Gombe - roughly 8 km, and far outside the
        // default max_ring of 4. Through Kinshasa traffic that driver is not a
        // usable answer, so dispatch should find nobody rather than reach.
        Driver::factory()->approved()->online()->withVehicle()
            ->at(-4.3667, 15.3667)->create();

        $delivery = $this->dispatch->dispatch($this->order());

        $this->assertSame(0, DispatchOffer::where('delivery_id', $delivery->id)->count());

        $attempt = DispatchAttempt::where('delivery_id', $delivery->id)->sole();
        $this->assertSame('no_drivers_available', $attempt->outcome);
        $this->assertSame((int) config('dispatch.max_ring'), $attempt->ring_reached);
    }

    #[Test]
    public function every_rejected_driver_is_recorded_with_the_rule_that_excluded_them(): void
    {
        Driver::factory()->approved()->online()->withVehicle()->at(-4.3167, 15.3000)
            ->create()->forceFill(['availability' => 'offline'])->save();
        Driver::factory()->online()->withVehicle()->at(-4.3167, 15.3000)->create(); // KYC pending

        $delivery = $this->dispatch->dispatch($this->order());
        $attempt = DispatchAttempt::where('delivery_id', $delivery->id)->sole();

        $reasons = $attempt->rejections()->pluck('reason')->sort()->values()->all();

        // This is what lets an operator answer "why did nobody get this order"
        // with a reason instead of a shrug.
        $this->assertSame([DriverEligibility::KYC, DriverEligibility::OFFLINE], $reasons);
    }

    #[Test]
    public function accepting_assigns_the_delivery_and_records_an_event(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        $assigned = $this->acceptance->accept($offer, $driver);

        $this->assertSame(DeliveryStage::Assigned, $assigned->stage);
        $this->assertSame($driver->id, $assigned->driver_id);
        $this->assertNotNull($assigned->assigned_at);
        $this->assertNotNull($assigned->pickup_eta_at);
        $this->assertSame(0, $assigned->pickup_grid_distance); // same cell as the branch

        $event = $assigned->events()->latest('id')->first();
        $this->assertSame('offerPending', $event->from_stage);
        $this->assertSame('assigned', $event->to_stage);

        // Working, so out of the fairness queue.
        $this->assertNull($driver->fresh()->idle_since);
    }

    #[Test]
    public function accepting_twice_returns_the_same_delivery(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        $first = $this->acceptance->accept($offer, $driver);
        $second = $this->acceptance->accept($offer->fresh(), $driver);

        // A lost response and an app retry must not create a second delivery,
        // nor tell the driver they lost a race against themselves.
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $delivery->events()->where('to_stage', 'assigned')->count());
    }

    #[Test]
    public function an_expired_offer_cannot_be_accepted(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        $offer->forceFill(['expires_at' => now()->subSecond()])->save();

        try {
            $this->acceptance->accept($offer->fresh(), $driver);
            $this->fail('An expired offer must not be acceptable.');
        } catch (DomainException $e) {
            $this->assertSame('OFFER_EXPIRED', $e->errorCode->value);
        }

        $this->assertNull($delivery->fresh()->driver_id);
    }

    #[Test]
    public function a_driver_cannot_accept_an_offer_made_to_someone_else(): void
    {
        $owner = Driver::factory()->readyInGombe()->create();
        $interloper = Driver::factory()->readyInGombe()->create();

        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();
        $this->assertSame($owner->id, $offer->driver_id);

        try {
            $this->acceptance->accept($offer, $interloper);
            $this->fail('Another driver must not be able to take this offer.');
        } catch (DomainException $e) {
            // Not-found rather than forbidden, so offer ids cannot be probed.
            $this->assertSame('NOT_FOUND', $e->errorCode->value);
        }
    }

    #[Test]
    public function a_driver_who_went_offline_while_deciding_loses_eligibility(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        // Eligibility can lapse in the seconds an offer sits on screen.
        $driver->forceFill(['availability' => 'offline'])->save();

        try {
            $this->acceptance->accept($offer, $driver->fresh());
            $this->fail('An ineligible driver must not be assigned.');
        } catch (DomainException $e) {
            $this->assertSame('OFFER_NO_LONGER_ELIGIBLE', $e->errorCode->value);
            $this->assertSame(DriverEligibility::OFFLINE, $e->details['reason']);
        }
    }

    #[Test]
    public function declining_passes_the_order_to_the_next_driver(): void
    {
        $first = Driver::factory()->readyInGombe()->idleFor(30)->create();
        $second = Driver::factory()->readyInGombe()->idleFor(5)->create();

        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        // The longer-idle driver is ranked first by the fairness term.
        $this->assertSame($first->id, $offer->driver_id);

        $this->acceptance->decline($offer, $first);

        $this->assertSame('declined', $offer->fresh()->status);

        $next = DispatchOffer::where('delivery_id', $delivery->id)
            ->where('status', 'offered')->sole();
        $this->assertSame($second->id, $next->driver_id);
    }

    #[Test]
    public function a_driver_who_declined_is_not_offered_the_same_order_again(): void
    {
        $only = Driver::factory()->readyInGombe()->create();

        $delivery = $this->dispatch->dispatch($this->order());
        $offer = DispatchOffer::where('delivery_id', $delivery->id)->sole();

        $this->acceptance->decline($offer, $only);

        $this->assertSame(
            0,
            DispatchOffer::where('delivery_id', $delivery->id)->where('status', 'offered')->count()
        );
    }

    #[Test]
    public function the_delivery_records_both_legs_of_the_route(): void
    {
        Driver::factory()->readyInGombe()->create();
        $delivery = $this->dispatch->dispatch($this->order());

        // Pickup distance drives ranking; the dropoff leg drives payout and
        // zone validation. Both are kept for ETA and reporting.
        $this->assertNotNull($delivery->dropoff_grid_distance);
        $this->assertNotNull($delivery->dropoff_eta_at);
        $this->assertGreaterThan(0, $delivery->payout_centimes);
    }
}
