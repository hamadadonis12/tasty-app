<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Dispatch\DispatchRanker;
use App\Application\Dispatch\DispatchService;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Ranking has to be reproducible.
 *
 * Not as a nicety: an operator looking at a dispatch decision needs it to be
 * explainable, and an explanation that would come out differently if you ran
 * it again is not one.
 */
final class DispatchRankingTest extends TestCase
{
    use RefreshDatabase;

    private DispatchRanker $ranker;

    private DispatchService $dispatch;

    private Branch $branch;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->ranker = app(DispatchRanker::class);
        $this->dispatch = app(DispatchService::class);
        $this->branch = Branch::factory()->create();
        $this->order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
    }

    private function rankIds(): array
    {
        $candidates = $this->dispatch->candidatesFor($this->order, $this->branch);

        return $this->ranker->rank($candidates, $this->order, $this->branch)
            ->map(fn (array $e): int => $e['driver']->id)->all();
    }

    #[Test]
    public function identical_drivers_break_the_tie_on_driver_id(): void
    {
        $first = Driver::factory()->readyInGombe()->create();
        $second = Driver::factory()->readyInGombe()->create();

        /*
         * These two are the same in every operational respect - same cell,
         * same vehicle, same idle_since. The only thing left to separate them
         * is the id, and it must, or the ordering is not total.
         *
         * This test caught a real defect: idle time was measured per driver
         * with a separate clock read, so two drivers with the same idle_since
         * differed by microseconds and the "tie" was decided by whichever
         * happened to be measured first.
         */
        $this->assertSame([$first->id, $second->id], $this->rankIds());
    }

    #[Test]
    public function the_same_inputs_rank_the_same_way_every_time(): void
    {
        Driver::factory()->readyInGombe()->create();
        Driver::factory()->readyInGombe()->idleFor(12)->create();
        Driver::factory()->approved()->online()->withVehicle()->at(-4.3220, 15.3040)->create();

        $runs = collect(range(1, 8))->map(fn (): array => $this->rankIds())->unique(fn ($r) => implode(',', $r));

        $this->assertCount(1, $runs, 'Ranking produced more than one ordering for the same data.');
    }

    #[Test]
    public function a_closer_driver_outranks_a_further_one(): void
    {
        // Further out, but idle far longer - distance still wins, because the
        // pickup weight is the largest term.
        $further = Driver::factory()->approved()->online()->withVehicle()
            ->at(-4.3220, 15.3040)->idleFor(45)->create();
        $closer = Driver::factory()->readyInGombe()->idleFor(1)->create();

        $this->assertSame([$closer->id, $further->id], $this->rankIds());
    }

    #[Test]
    public function among_equals_the_longest_waiting_driver_goes_first(): void
    {
        $recent = Driver::factory()->readyInGombe()->idleFor(2)->create();
        $waiting = Driver::factory()->readyInGombe()->idleFor(40)->create();

        // Same cell, same vehicle. Fairness is the only thing between them.
        $this->assertSame([$waiting->id, $recent->id], $this->rankIds());
    }

    #[Test]
    public function arriving_long_before_the_food_is_ready_is_not_rewarded(): void
    {
        $order = Order::factory()->create([
            'branch_id' => $this->branch->id,
            'status' => 'preparing',
            'accepted_at' => now(),
            'ready_at' => null,
        ]);
        $this->branch->forceFill(['preparation_minutes' => 25])->save();

        $atTheDoor = Driver::factory()->readyInGombe()->idleFor(1)->create();
        $aRingAway = Driver::factory()->approved()->online()->withVehicle()
            ->at(-4.3220, 15.3040)->idleFor(30)->create();

        $ranked = $this->ranker->rank(
            $this->dispatch->candidatesFor($order, $this->branch->fresh()),
            $order,
            $this->branch->fresh()
        );

        /*
         * With 25 minutes of preparation still to run, both drivers arrive
         * well before the food does, so neither is penalised for lateness and
         * the ETA term contributes nothing. Fairness then decides, and the
         * driver who has been waiting half an hour gets the work rather than
         * the one who would otherwise stand outside the kitchen.
         */
        $this->assertSame(0.0, $this->latenessTermFor($ranked, $atTheDoor->id));
        $this->assertSame(0.0, $this->latenessTermFor($ranked, $aRingAway->id));
        $this->assertSame($aRingAway->id, $ranked->first()['driver']->id);
    }

    /**
     * The lateness the ranker would have charged: pickup minutes beyond what
     * the kitchen still needs, floored at zero.
     */
    private function latenessTermFor($ranked, int $driverId): float
    {
        $entry = $ranked->firstWhere(fn (array $e): bool => $e['driver']->id === $driverId);
        $prepRemaining = 25.0;

        return max(0.0, $entry['pickup_minutes'] - $prepRemaining);
    }

    #[Test]
    public function fairness_never_overturns_a_materially_closer_driver(): void
    {
        // Parked all morning, and three rings out - past the far edge of a
        // realistic pickup radius.
        $longWait = Driver::factory()->approved()->online()->withVehicle()
            ->at(-4.3400, 15.3200)->idleFor(240)->create();

        $atTheDoor = Driver::factory()->readyInGombe()->idleFor(0)->create();

        // Uncapped, four hours of waiting would be worth more than the whole
        // search radius and would drag this driver across the city past
        // someone standing at the restaurant - slower for the customer, colder
        // food, and a long unpaid ride for the driver.
        $this->assertSame([$atTheDoor->id, $longWait->id], $this->rankIds());
    }

    #[Test]
    public function the_fairness_credit_stops_growing_at_the_cap(): void
    {
        $atCap = Driver::factory()->readyInGombe()
            ->idleFor((int) config('dispatch.fairness_cap_minutes'))->create();
        $farBeyondCap = Driver::factory()->readyInGombe()->idleFor(600)->create();

        $ranked = $this->ranker->rank(
            $this->dispatch->candidatesFor($this->order, $this->branch),
            $this->order,
            $this->branch
        );

        $scores = $ranked->mapWithKeys(fn (array $e): array => [$e['driver']->id => $e['score']]);

        // Ten hours of waiting scores exactly the same as fifteen minutes:
        // the cap bounds what fairness can be worth, so it cannot grow until
        // it outweighs distance.
        $this->assertSame($scores[$atCap->id], $scores[$farBeyondCap->id]);

        // It still decides the order, though. Once scores tie, the comparator
        // falls back to the real wait before it falls back to the id - so the
        // cap limits fairness's power over distance without making the system
        // indifferent between someone who waited ten hours and someone who
        // waited fifteen minutes.
        $this->assertSame([$farBeyondCap->id, $atCap->id], $this->rankIds());
    }

    #[Test]
    public function ranks_are_recorded_on_the_offer_for_later_explanation(): void
    {
        Driver::factory()->readyInGombe()->create();

        $delivery = $this->dispatch->dispatch($this->order);
        $offer = $delivery->offers()->sole();

        // Stored so an admin can see not just who was asked, but where they
        // stood and what the model thought of them.
        $this->assertSame(1, $offer->rank);
        $this->assertNotNull($offer->score);
    }
}
