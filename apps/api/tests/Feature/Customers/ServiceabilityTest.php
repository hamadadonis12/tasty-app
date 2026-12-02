<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\ServiceabilityService;
use App\Domain\Providers\H3Index;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\Promotion;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Which restaurants a customer can see, and why.
 *
 * The example the brief gives is the one that matters: a restaurant serves the
 * saved Home address, the customer moves outside its zone, and it disappears -
 * then returns when Home is selected again. These tests are that story.
 */
final class ServiceabilityTest extends TestCase
{
    use RefreshDatabase;

    private ServiceabilityService $service;

    /** Gombe, and a point eleven H3 rings away in Limete. */
    private const HOME = [-4.3167, 15.3000];

    private const FAR_AWAY = [-4.3667, 15.3667];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-29 09:00:00', 'UTC'));
        $this->service = app(ServiceabilityService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function openBranch(string $name, ?DeliveryZone $zone = null, array $at = self::HOME): Branch
    {
        $branch = Branch::factory()->at($at[0], $at[1])->create([
            'restaurant_id' => Restaurant::factory()->create(['name' => $name])->id,
            'name' => $name,
            'delivery_zone_id' => $zone?->id,
        ]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $branch->id]);
        }

        return $branch->fresh();
    }

    private function zoneCovering(array ...$points): DeliveryZone
    {
        $zone = DeliveryZone::create(['name' => 'Zone', 'active' => true]);
        $h3 = app(H3Index::class);

        foreach ($points as $point) {
            DeliveryZoneCell::create([
                'delivery_zone_id' => $zone->id,
                'h3_cell' => $h3->latLngToCell($point[0], $point[1], (int) config('dispatch.h3.resolution')),
            ]);
        }

        return $zone;
    }

    #[Test]
    public function a_restaurant_whose_zone_covers_the_address_appears(): void
    {
        $this->openBranch('Burger Lab', $this->zoneCovering(self::HOME));

        $results = $this->service->serviceableBranches(...self::HOME);

        $this->assertCount(1, $results);
        $this->assertSame('Burger Lab', $results->first()['branch']->restaurant->name);
        $this->assertTrue($results->first()['orderable']);
    }

    #[Test]
    public function the_same_restaurant_disappears_from_an_address_it_cannot_reach(): void
    {
        $this->openBranch('Burger Lab', $this->zoneCovering(self::HOME));

        // The customer has moved to Limete - eleven rings away, across the city.
        $results = $this->service->serviceableBranches(...self::FAR_AWAY);

        $this->assertCount(0, $results, 'A restaurant appeared at an address its zone does not cover.');
    }

    #[Test]
    public function it_returns_when_the_customer_selects_home_again(): void
    {
        $this->openBranch('Burger Lab', $this->zoneCovering(self::HOME));

        $this->assertCount(0, $this->service->serviceableBranches(...self::FAR_AWAY));
        $this->assertCount(1, $this->service->serviceableBranches(...self::HOME));
    }

    #[Test]
    public function a_branch_with_no_zone_serves_the_city_around_it(): void
    {
        // Not yet zoned by an operator. Being invisible until someone draws a
        // polygon would be a worse default than serving the city.
        $branch = $this->openBranch('Shawarmama');

        $this->assertCount(1, $this->service->serviceableBranches(...self::FAR_AWAY));
        $this->assertTrue($this->service->branchCovers($branch, ...self::FAR_AWAY));
    }

    #[Test]
    public function a_branch_with_no_zone_does_not_deliver_across_the_country(): void
    {
        $branch = $this->openBranch('Shawarmama');

        // Lubumbashi, about 1,500 km away (audit NF-025).
        $this->assertCount(0, $this->service->serviceableBranches(-11.6609, 27.4794));
        $this->assertFalse($this->service->branchCovers($branch, -11.6609, 27.4794));

        // And the reach is a setting.
        config(['orders.unzoned_max_rings' => 5]);
        $this->assertCount(0, $this->service->serviceableBranches(...self::FAR_AWAY));
    }

    #[Test]
    public function a_suspended_restaurant_is_hidden_wherever_you_stand(): void
    {
        $branch = $this->openBranch('Burger Lab', $this->zoneCovering(self::HOME));
        $branch->restaurant->forceFill(['status' => 'suspended'])->save();

        $this->assertCount(0, $this->service->serviceableBranches(...self::HOME));
    }

    #[Test]
    public function a_closed_branch_is_shown_but_not_orderable(): void
    {
        $zone = $this->zoneCovering(self::HOME);

        // No hours at all: covered, but shut.
        $branch = Branch::factory()->create([
            'restaurant_id' => Restaurant::factory()->create(['name' => 'Night Owl'])->id,
            'delivery_zone_id' => $zone->id,
        ]);

        $results = $this->service->serviceableBranches(...self::HOME);
        $row = $results->firstWhere('branch.id', $branch->id);

        // Visible, so a customer can see it exists and when it opens - and
        // firmly not orderable.
        $this->assertNotNull($row);
        $this->assertFalse($row['is_open']);
        $this->assertFalse($row['orderable']);
    }

    #[Test]
    public function a_promotion_cannot_pull_in_a_restaurant_that_cannot_reach_you(): void
    {
        $far = $this->openBranch('Far Away Grill', $this->zoneCovering(self::FAR_AWAY), self::FAR_AWAY);
        $near = $this->openBranch('Burger Lab', $this->zoneCovering(self::HOME));

        Promotion::factory()->priority(99)->create(['restaurant_id' => $far->restaurant_id]);

        $results = $this->service->serviceableBranches(...self::HOME);

        // Ranking runs over what is already serviceable. A promotion buys
        // position among reachable restaurants, never entry.
        $this->assertCount(1, $results);
        $this->assertSame($near->id, $results->first()['branch']->id);
    }

    #[Test]
    public function a_promotion_does_order_the_restaurants_that_can_reach_you(): void
    {
        $zone = $this->zoneCovering(self::HOME);
        $plain = $this->openBranch('Plain Diner', $zone);
        $promoted = $this->openBranch('Burger Lab', $zone);

        Promotion::factory()->priority(50)->create(['restaurant_id' => $promoted->restaurant_id]);

        $results = $this->service->serviceableBranches(...self::HOME);

        $this->assertSame($promoted->id, $results->first()['branch']->id);
        $this->assertTrue($results->first()['promoted']);
        $this->assertNotNull($plain->id);
    }

    #[Test]
    public function the_eta_includes_preparation_and_says_it_is_estimated(): void
    {
        $this->openBranch('Burger Lab', $this->zoneCovering(self::HOME));

        $eta = $this->service->serviceableBranches(...self::HOME)->first()['eta'];

        $this->assertGreaterThan(0, $eta['minutes']);
        $this->assertSame('h3-grid', $eta['estimator']);
        // Never presented as a road-routing time.
        $this->assertTrue($eta['simulated']);
    }

    #[Test]
    public function the_check_endpoint_answers_plainly(): void
    {
        $this->openBranch('Burger Lab', $this->zoneCovering(self::HOME));

        $covered = $this->service->check(...self::HOME);
        $uncovered = $this->service->check(...self::FAR_AWAY);

        $this->assertTrue($covered['serviceable']);
        $this->assertSame(1, $covered['branch_count']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{15}$/', $covered['h3_cell']);

        $this->assertFalse($uncovered['serviceable']);
        $this->assertSame(0, $uncovered['branch_count']);
    }

    #[Test]
    public function a_specific_branch_can_be_asked_whether_it_reaches_a_point(): void
    {
        $branch = $this->openBranch('Burger Lab', $this->zoneCovering(self::HOME));

        // The question when a cart already exists: not "what can I order" but
        // "can this kitchen still reach me".
        $this->assertTrue($this->service->branchCovers($branch, ...self::HOME));
        $this->assertFalse($this->service->branchCovers($branch, ...self::FAR_AWAY));
    }

    #[Test]
    public function an_inactive_zone_delivers_nowhere(): void
    {
        $zone = $this->zoneCovering(self::HOME);
        $branch = $this->openBranch('Burger Lab', $zone);

        $zone->forceFill(['active' => false])->save();

        // A switched-off zone used to mean "deliver anywhere" for carts and
        // dispatch while the restaurant list hid the branch (audit G-141).
        // Now every part of the system agrees: it delivers nowhere.
        $this->assertFalse($this->service->branchCovers($branch->fresh(), ...self::FAR_AWAY));
        $this->assertFalse($this->service->branchCovers($branch->fresh(), ...self::HOME));
    }
}
