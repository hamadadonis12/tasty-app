<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Dispatch\OfferSweeper;
use App\Models\Branch;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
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
}
