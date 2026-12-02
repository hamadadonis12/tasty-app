<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Dispatch\OfferSweeper;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\RealtimeEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Offers that lapse have to be closed.
 *
 * Found on a running system rather than in a test: an offer whose deadline
 * passes stays at status 'offered' forever, and dispatch will not re-offer a
 * delivery to a driver who already holds an open offer for it. So the order
 * quietly stopped being dispatched to anyone - it looked like dispatch was
 * broken when it was doing exactly what it was told.
 */
final class OfferSweeperTest extends TestCase
{
    use RefreshDatabase;

    private OfferSweeper $sweeper;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->sweeper = app(OfferSweeper::class);
        $this->branch = Branch::factory()->create();
    }

    #[Test]
    public function a_lapsed_offer_is_marked_expired(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        $delivery = app(DispatchService::class)->dispatch($order);
        $offer = $delivery->offers()->sole();

        $offer->forceFill(['expires_at' => now()->subMinute()])->save();

        $result = $this->sweeper->sweep();

        $this->assertSame(1, $result['expired']);
        $this->assertSame('expired', $offer->fresh()->status);
        $this->assertNotNull($offer->fresh()->responded_at);
        $this->assertNotNull($driver->id);
    }

    #[Test]
    public function the_driver_is_told_when_an_offer_runs_out_or_the_order_is_cancelled(): void
    {
        // Audit NF-043: phones no longer depend on their own clock.
        $driver = Driver::factory()->readyInGombe()->create();
        $heard = fn (string $type): bool => RealtimeEvent::where('type', $type)
            ->where('audience_type', 'driver')->where('audience_id', $driver->id)->exists();

        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery->offers()->sole()->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->sweeper->sweep();
        $this->assertTrue($heard('offer.expired'));

        // Offered again later, then the customer cancels while it is open.
        $this->travel(5)->minutes();
        $driver->currentLocation->forceFill(['recorded_at' => now()])->save();
        $second = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        app(DispatchService::class)->dispatch($second);
        $this->assertSame('offered', DispatchOffer::where('driver_id', $driver->id)->latest('id')->first()->status);

        app(OrderStateMachine::class)->transition($second->fresh(), OrderStatus::Cancelled, reason: 'Changed my mind');
        $this->assertTrue($heard('offer.taken'));
    }

    #[Test]
    public function the_driver_becomes_available_again_immediately(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery->offers()->sole()->forceFill(['expires_at' => now()->subMinute()])->save();

        // Assigned drivers leave the fairness queue; a driver who merely let an
        // offer lapse should rejoin it rather than waiting out a timeout they
        // imagined they were serving.
        $driver->forceFill(['idle_since' => null])->save();

        $this->sweeper->sweep();

        $this->assertNotNull($driver->fresh()->idle_since);
    }

    #[Test]
    public function the_delivery_is_offered_to_someone_else(): void
    {
        $first = Driver::factory()->readyInGombe()->idleFor(30)->create();
        $second = Driver::factory()->readyInGombe()->idleFor(5)->create();

        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        $offer = $delivery->offers()->sole();
        $this->assertSame($first->id, $offer->driver_id);

        $offer->forceFill(['expires_at' => now()->subMinute()])->save();

        $result = $this->sweeper->sweep();

        $this->assertSame(1, $result['redispatched']);

        $next = $delivery->offers()->where('status', 'offered')->sole();
        $this->assertSame($second->id, $next->driver_id);
    }

    #[Test]
    public function an_offer_still_within_its_deadline_is_left_alone(): void
    {
        Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        app(DispatchService::class)->dispatch($order);

        $result = $this->sweeper->sweep();

        $this->assertSame(0, $result['expired']);
        $this->assertSame('offered', DispatchOffer::sole()->status);
    }

    #[Test]
    public function an_acceptance_that_lands_in_the_same_moment_wins(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        $delivery = app(DispatchService::class)->dispatch($order);
        $offer = $delivery->offers()->sole();

        // Accepted a moment before the sweeper ran, with a deadline that has
        // since passed. The update is conditional on the row still being
        // 'offered', so the acceptance is not overwritten.
        $offer->forceFill(['status' => 'accepted', 'expires_at' => now()->subSecond()])->save();

        $this->sweeper->sweep();

        $this->assertSame('accepted', $offer->fresh()->status);
        $this->assertNotNull($driver->id);
    }

    #[Test]
    public function a_delivery_someone_already_took_is_not_re_dispatched(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        Driver::factory()->readyInGombe()->create();

        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        app(OfferAcceptance::class)
            ->accept($delivery->offers()->sole(), Driver::find($delivery->offers()->sole()->driver_id));

        $result = $this->sweeper->sweep();

        $this->assertSame(0, $result['redispatched']);
        $this->assertNotNull($driver->id);
    }

    #[Test]
    public function sweeping_an_empty_queue_does_nothing(): void
    {
        $this->assertSame(['expired' => 0, 'redispatched' => 0], $this->sweeper->sweep());
    }

    // --- A missed offer is not a refusal --------------------------------------------

    /** The only driver nearby, with an offer they let lapse a moment ago. */
    private function missedBySoleDriver(): array
    {
        // Positions stay fresh while the clock is moved forward below.
        config(['dispatch.location_ttl_seconds' => 3600]);

        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery->offers()->sole()->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->sweeper->sweep();

        return [$driver, $delivery];
    }

    #[Test]
    public function the_only_driver_is_asked_again_after_a_missed_offer(): void
    {
        [$driver, $delivery] = $this->missedBySoleDriver();

        // Straight after the miss: nobody to ask, so the order waits.
        $this->assertSame(0, $delivery->offers()->where('status', 'offered')->count());

        $this->travel(config('dispatch.expired_retry_after_seconds') + 5)->seconds();
        $result = $this->sweeper->sweep();

        $this->assertSame(1, $result['redispatched']);
        $this->assertSame($driver->id, $delivery->offers()->where('status', 'offered')->sole()->driver_id);
    }

    #[Test]
    public function a_driver_who_declined_is_not_asked_again(): void
    {
        [, $delivery] = $this->missedBySoleDriver();
        $delivery->offers()->sole()->forceFill(['status' => 'declined'])->save();

        $this->travel(config('dispatch.expired_retry_after_seconds') + 5)->seconds();
        $this->sweeper->sweep();

        $this->assertSame(0, $delivery->offers()->where('status', 'offered')->count());
    }

    #[Test]
    public function a_driver_who_keeps_missing_is_eventually_left_to_the_admin(): void
    {
        [, $delivery] = $this->missedBySoleDriver();
        $turns = (int) config('dispatch.expired_retry_max_turns');

        for ($turn = 2; $turn <= $turns + 1; $turn++) {
            $this->travel(config('dispatch.expired_retry_after_seconds') + 5)->seconds();
            $this->sweeper->sweep();
            $open = $delivery->offers()->where('status', 'offered')->first();

            if ($turn <= $turns) {
                $this->assertNotNull($open, "turn {$turn} should have been offered");
                $open->forceFill(['expires_at' => now()->subSecond()])->save();
                $this->sweeper->sweep();
            } else {
                $this->assertNull($open, 'offered beyond the limit');
            }
        }

        $this->assertSame($turns, $delivery->offers()->where('status', 'expired')->count());
    }

    #[Test]
    public function a_cancelled_order_is_never_offered_to_a_driver_again(): void
    {
        [, $delivery] = $this->missedBySoleDriver();
        $delivery->order->forceFill(['status' => OrderStatus::Cancelled])->save();

        $this->travel(config('dispatch.expired_retry_after_seconds') + 5)->seconds();
        $result = $this->sweeper->sweep();

        $this->assertSame(0, $result['redispatched']);
        $this->assertSame(0, $delivery->offers()->where('status', 'offered')->count());
    }

    #[Test]
    public function a_lapsed_offer_on_a_cancelled_order_is_closed_and_not_re_offered(): void
    {
        Driver::factory()->readyInGombe()->create();
        Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $offer = $delivery->offers()->where('status', 'offered')->firstOrFail();

        $order->forceFill(['status' => OrderStatus::Cancelled])->save();
        $offer->forceFill(['expires_at' => now()->subMinute()])->save();

        $result = $this->sweeper->sweep();

        $this->assertSame('expired', $offer->fresh()->status);
        $this->assertSame(0, $result['redispatched']);
        $this->assertSame(0, $delivery->offers()->where('status', 'offered')->count());
    }

    #[Test]
    public function a_lapsed_offer_is_offered_to_one_more_driver_not_two(): void
    {
        config(['dispatch.broadcast_count' => 1]);
        $first = Driver::factory()->readyInGombe()->idleFor(30)->create();
        Driver::factory()->readyInGombe()->idleFor(20)->create();
        Driver::factory()->readyInGombe()->idleFor(10)->create();

        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $this->travel(1)->minutes();
        $delivery->offers()->sole()->forceFill(['expires_at' => now()->subSecond()])->save();

        $this->sweeper->sweep();

        // One driver at a time means one (audit NF-032).
        $this->assertSame(1, $delivery->offers()->where('status', 'offered')->count());
        $this->assertNotSame($first->id, $delivery->offers()->where('status', 'offered')->sole()->driver_id);
    }

    #[Test]
    public function a_driver_being_asked_about_one_order_is_not_asked_about_another(): void
    {
        $only = Driver::factory()->readyInGombe()->create();

        $a = app(DispatchService::class)->dispatch(Order::factory()->ready()->create(['branch_id' => $this->branch->id]));
        $b = app(DispatchService::class)->dispatch(Order::factory()->ready()->create(['branch_id' => $this->branch->id]));

        // Audit NF-033: the second order waits for a free driver instead of
        // sitting on an offer the driver cannot take at the same time.
        $this->assertSame($only->id, $a->offers()->sole()->driver_id);
        $this->assertSame(0, $b->offers()->count());
    }

    #[Test]
    public function the_database_refuses_a_second_open_offer_for_the_same_driver(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = app(DispatchService::class)->dispatch(Order::factory()->ready()->create(['branch_id' => $this->branch->id]));
        $other = app(DispatchService::class)->dispatch(Order::factory()->ready()->create(['branch_id' => $this->branch->id]));

        $this->expectException(UniqueConstraintViolationException::class);

        DispatchOffer::create([
            'delivery_id' => $other->id, 'driver_id' => $driver->id, 'status' => 'offered',
            'rank' => 1, 'score' => 0, 'expires_at' => now()->addMinute(), 'offered_at' => now(),
        ]);
        $this->assertNotNull($delivery);
    }

    #[Test]
    public function an_order_nobody_will_take_is_cancelled_after_the_wait_and_the_customer_told_why(): void
    {
        config(['dispatch.starved_cancel_after_minutes' => 45]);
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        // No driver at all: the delivery waits with no offer.
        $delivery = app(DispatchService::class)->dispatch($order);
        $this->assertSame(0, $delivery->offers()->count());

        $this->travel(30)->minutes();
        $this->sweeper->sweep();
        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);

        // Audit G-134: not asked about every minute for ever.
        $this->travel(16)->minutes();
        $this->sweeper->sweep();

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame('cancelled', $delivery->fresh()->stage->value);
    }

    #[Test]
    public function an_order_a_driver_is_carrying_is_never_cancelled_by_the_wait(): void
    {
        config(['dispatch.starved_cancel_after_minutes' => 1]);
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $driver);

        $this->travel(10)->minutes();
        $this->sweeper->sweep();

        $this->assertNotSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    #[Test]
    public function two_dispatches_of_the_same_order_at_once_share_one_delivery(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        // This caller read the order before the other one created its delivery.
        $stale = Order::query()->findOrFail($order->id);
        $stale->setRelation('delivery', null);
        $winner = app(DispatchService::class)->dispatch($order->fresh());

        // Audit G-154: the loser uses the winner's delivery, no server error.
        $loser = app(DispatchService::class)->dispatch($stale);

        $this->assertSame($winner->id, $loser->id);
        $this->assertSame(1, Delivery::count());
    }
}
