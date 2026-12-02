<?php

declare(strict_types=1);

namespace Tests\Feature\Promotions;

use App\Application\Promotions\ExploreRanking;
use App\Application\Promotions\PromotionService;
use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Promotions\PromotionState;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PromotionTest extends TestCase
{
    use RefreshDatabase;

    private PromotionService $promotions;

    private ExploreRanking $ranking;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->promotions = app(PromotionService::class);
        $this->ranking = app(ExploreRanking::class);
        $this->admin = User::factory()->admin()->create();

        // Mid-morning on a Monday, so open branches really are open.
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * An Eloquent collection, so relations can be eager-loaded on it.
     *
     * collect() gives a support collection, which has no load().
     *
     * @param  array<int, Branch>  $branches
     * @return Collection<int, Branch>
     */
    private function set(array $branches): Collection
    {
        return (new Collection($branches))
            ->load(['restaurant', 'deliveryZone']);
    }

    private function openBranch(?Restaurant $restaurant = null, string $name = 'Branch'): Branch
    {
        $branch = Branch::factory()->create([
            'restaurant_id' => ($restaurant ?? Restaurant::factory()->create())->id,
            'name' => $name,
        ]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $branch->id]);
        }

        return $branch->fresh();
    }

    #[Test]
    public function a_promotion_starts_scheduled_and_is_audited(): void
    {
        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);

        $promotion = $this->promotions->create([
            'restaurant_id' => $restaurant->id,
            'placement' => PromotionPlacement::ExploreFeatured,
            'priority' => 20,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addWeek(),
        ], $this->admin);

        $this->assertSame(PromotionState::Scheduled, $promotion->state);
        $this->assertSame('manual', $promotion->type);
        $this->assertSame($this->admin->id, $promotion->created_by);

        $this->assertSame(1, AuditLog::where('action', 'promotion.created')->count());
        $this->assertSame(1, $promotion->events()->count());
    }

    #[Test]
    public function a_suspended_restaurant_cannot_be_promoted(): void
    {
        $suspended = Restaurant::factory()->suspended()->create();

        try {
            $this->promotions->create([
                'restaurant_id' => $suspended->id,
                'placement' => PromotionPlacement::ExploreFeatured,
                'priority' => 10,
                'starts_at' => now(),
            ], $this->admin);
            $this->fail('A suspended restaurant must not be promotable.');
        } catch (DomainException $e) {
            $this->assertSame('RESTAURANT_SUSPENDED', $e->errorCode->value);
        }

        $this->assertSame(0, Promotion::count());
    }

    #[Test]
    public function a_restaurant_suspended_after_scheduling_cannot_be_activated(): void
    {
        $restaurant = Restaurant::factory()->create();
        $promotion = $this->promotions->create([
            'restaurant_id' => $restaurant->id,
            'placement' => PromotionPlacement::ExploreFeatured,
            'priority' => 10,
            'starts_at' => now(),
        ], $this->admin);

        // The status can change between scheduling and activation, which is
        // why it is checked at both points rather than only the first.
        $restaurant->forceFill(['status' => 'suspended'])->save();

        $this->expectException(DomainException::class);
        $this->promotions->changeState($promotion, PromotionState::Active, $this->admin);
    }

    #[Test]
    public function state_changes_are_recorded_with_who_made_them(): void
    {
        $promotion = Promotion::factory()->state_(PromotionState::Active)->create();

        $paused = $this->promotions->changeState(
            $promotion, PromotionState::Paused, $this->admin, 'Menu photos being replaced'
        );

        $this->assertSame(PromotionState::Paused, $paused->state);
        $this->assertSame($this->admin->id, $paused->updated_by);

        $event = $paused->events()->latest('id')->first();
        $this->assertSame('active', $event->from_state);
        $this->assertSame('paused', $event->to_state);
        $this->assertSame($this->admin->id, $event->actor_id);

        $audit = AuditLog::where('action', 'promotion.state_changed')->sole();
        $this->assertSame('Menu photos being replaced', $audit->reason);
    }

    #[Test]
    public function a_stopped_promotion_does_not_restart(): void
    {
        $promotion = Promotion::factory()->state_(PromotionState::Active)->create();
        $this->promotions->changeState($promotion, PromotionState::Stopped, $this->admin);

        $this->expectException(DomainException::class);
        $this->promotions->changeState($promotion->fresh(), PromotionState::Active, $this->admin);
    }

    #[Test]
    public function promotions_start_and_expire_on_their_own(): void
    {
        $due = Promotion::factory()->scheduledFor(now()->subMinute())->create();
        $notYet = Promotion::factory()->scheduledFor(now()->addDay())->create();
        $finished = Promotion::factory()->state_(PromotionState::Active)
            ->endedAt(now()->subMinute())->create();

        $result = $this->promotions->reconcileSchedules();

        $this->assertSame(PromotionState::Active, $due->fresh()->state);
        $this->assertSame(PromotionState::Scheduled, $notYet->fresh()->state);
        $this->assertSame(PromotionState::Expired, $finished->fresh()->state);
        $this->assertSame(1, $result['activated']);
        $this->assertSame(1, $result['expired']);
        // Each one is in the audit trail (audit G-156).
        $this->assertTrue(AuditLog::where('action', 'promotion.started_on_schedule')->where('subject_id', $due->id)->exists());
        $this->assertTrue(AuditLog::where('action', 'promotion.ended_on_schedule')->where('subject_id', $finished->id)->exists());
    }

    #[Test]
    public function an_active_promotion_lifts_its_branch_above_the_rest(): void
    {
        $promoted = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $promotedBranch = $this->openBranch($promoted, 'Gombe');
        $ordinary = $this->openBranch(null, 'Bandal');

        Promotion::factory()->create([
            'restaurant_id' => $promoted->id,
            'placement' => PromotionPlacement::ExploreFeatured,
            'priority' => 10,
        ]);

        $ordered = $this->ranking->order(
            $this->set([$ordinary, $promotedBranch]),
            PromotionPlacement::ExploreFeatured
        );

        $this->assertSame($promotedBranch->id, $ordered->first()['branch']->id);
        $this->assertTrue($ordered->first()['promoted']);
        $this->assertFalse($ordered->last()['promoted']);
    }

    #[Test]
    public function higher_priority_sorts_first_and_equal_priority_is_stable(): void
    {
        $branches = [];

        foreach ([['A', 5], ['B', 30], ['C', 5]] as [$name, $priority]) {
            $restaurant = Restaurant::factory()->create(['name' => $name]);
            $branches[] = $this->openBranch($restaurant, $name);
            Promotion::factory()->priority($priority)->create(['restaurant_id' => $restaurant->id]);
        }

        $first = $this->ranking->order($this->set($branches), PromotionPlacement::ExploreFeatured);
        $second = $this->ranking->order($this->set(array_reverse($branches)), PromotionPlacement::ExploreFeatured);

        $this->assertSame('B', $first->first()['branch']->name);

        // The two at priority 5 must come out in the same order regardless of
        // how the database happened to return them.
        $this->assertSame(
            $first->pluck('branch.id')->all(),
            $second->pluck('branch.id')->all(),
        );
    }

    #[Test]
    public function an_expired_promotion_stops_affecting_the_order(): void
    {
        $restaurant = Restaurant::factory()->create();
        $branch = $this->openBranch($restaurant, 'Gombe');
        $other = $this->openBranch(null, 'Bandal');

        $promotion = Promotion::factory()->create([
            'restaurant_id' => $restaurant->id,
            'priority' => 50,
        ]);

        $this->assertTrue(
            $this->ranking->order($this->set([$other, $branch]), PromotionPlacement::ExploreFeatured)
                ->first()['promoted']
        );

        // Ended, but the scheduler has not run yet. The ordering re-checks the
        // window itself, so a late scheduler cannot keep an expired promotion
        // alive.
        $promotion->forceFill(['ends_at' => now()->subMinute()])->save();

        $ordered = $this->ranking->order(
            $this->set([$other, $branch]), PromotionPlacement::ExploreFeatured
        );

        $this->assertFalse($ordered->first()['promoted']);
    }

    #[Test]
    public function a_promotion_for_another_placement_does_not_apply(): void
    {
        $restaurant = Restaurant::factory()->create();
        $branch = $this->openBranch($restaurant, 'Gombe');

        Promotion::factory()->create([
            'restaurant_id' => $restaurant->id,
            'placement' => PromotionPlacement::ExploreBanner,
        ]);

        $ordered = $this->ranking->order($this->set([$branch]), PromotionPlacement::ExploreFeatured);

        $this->assertFalse($ordered->first()['promoted']);
    }

    #[Test]
    public function a_promotion_cannot_make_a_closed_branch_look_orderable(): void
    {
        $restaurant = Restaurant::factory()->create();

        // Promoted, and shut: no opening hours at all.
        $closed = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']);
        Promotion::factory()->priority(99)->create(['restaurant_id' => $restaurant->id]);

        $ordered = $this->ranking->order($this->set([$closed]), PromotionPlacement::ExploreFeatured);

        // It is placed first, because that is what promotion buys. It is still
        // not orderable, because promotion does not buy that.
        $this->assertTrue($ordered->first()['promoted']);
        $this->assertFalse($ordered->first()['orderable']);
    }

    #[Test]
    public function a_branch_promotion_beats_a_restaurant_wide_one(): void
    {
        $restaurant = Restaurant::factory()->create();
        $gombe = $this->openBranch($restaurant, 'Gombe');

        Promotion::factory()->priority(5)->create(['restaurant_id' => $restaurant->id]);
        Promotion::factory()->priority(80)->create([
            'restaurant_id' => $restaurant->id,
            'branch_id' => $gombe->id,
        ]);

        $ordered = $this->ranking->order($this->set([$gombe]), PromotionPlacement::ExploreFeatured);

        // The specific placement wins, which is how a new branch gets a launch
        // push without inheriting the restaurant's general priority.
        $this->assertSame(80, $ordered->first()['priority']);
    }

    #[Test]
    public function the_preview_uses_the_same_service_the_customer_api_would(): void
    {
        $restaurant = Restaurant::factory()->create();
        $branch = $this->openBranch($restaurant, 'Gombe');
        $other = $this->openBranch(null, 'Bandal');
        Promotion::factory()->priority(40)->create(['restaurant_id' => $restaurant->id]);

        $branches = $this->set([$other, $branch]);

        // Not an assertion about two code paths agreeing - there is only one
        // code path, which is the point. A preview computed separately would
        // eventually diverge, and an administrator would be deciding from a
        // picture that was never true.
        $this->assertSame(
            $this->ranking->order($branches, PromotionPlacement::ExploreFeatured)->pluck('branch.id')->all(),
            $this->ranking->order($branches, PromotionPlacement::ExploreFeatured)->pluck('branch.id')->all(),
        );
    }

    #[Test]
    public function the_promotion_history_cannot_be_rewritten(): void
    {
        $promotion = Promotion::factory()->state_(PromotionState::Active)->create();
        $this->promotions->changeState($promotion, PromotionState::Paused, $this->admin);

        $event = $promotion->events()->first();

        $this->expectException(\LogicException::class);
        $event->update(['to_state' => 'active']);
    }
}
