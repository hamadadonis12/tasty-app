<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Orders\OrderScheduling;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging QA R9: pick-up slots ran up to 23:00, the closing time itself, so
 * a customer could be sent to collect food as the restaurant shut. A pick-up
 * slot now ends by closing time; delivery is unchanged.
 *
 * The clock: 10:00 in Kinshasa (09:00 UTC). The branch is open 08:00-22:00
 * and prepares in 20 minutes.
 */
final class PickupSlotsBeforeClosingTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'preparation_minutes' => 20, 'timezone' => 'Africa/Kinshasa']);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> Today's slot start times on the branch's clock. */
    private function today(string $channel, int $travel = 0): array
    {
        $out = [];
        foreach (app(OrderScheduling::class)->slots($this->branch, $travel, channel: $channel) as $slot) {
            $local = $slot['starts_at']->setTimezone('Africa/Kinshasa');
            if ($local->toDateString() === '2026-12-03') {
                $out[] = $local->format('H:i');
            }
        }

        return $out;
    }

    #[Test]
    public function the_last_pick_up_slot_ends_by_closing_time(): void
    {
        $step = OrderScheduling::slotMinutes();
        $slots = $this->today('pickup');

        $this->assertNotContains('22:00', $slots);
        $this->assertSame(CarbonImmutable::parse('2026-12-03 22:00')->subMinutes($step)->format('H:i'), end($slots));
        // The first still allows for preparation: 10:00 + 20 minutes, on the grid.
        $this->assertGreaterThanOrEqual('10:20', $slots[0]);
    }

    #[Test]
    public function a_pick_up_at_closing_time_is_refused_when_booked(): void
    {
        $scheduling = app(OrderScheduling::class);
        $closing = CarbonImmutable::parse('2026-12-03 22:00', 'Africa/Kinshasa')->utc();

        try {
            $scheduling->assertBookable($this->branch, $closing, 0, channel: 'pickup');
            $this->fail('A pick-up at closing time was accepted.');
        } catch (DomainException $e) {
            $this->assertSame('branch_closed', $e->details['reason'] ?? null);
        }

        $last = $closing->subMinutes(OrderScheduling::slotMinutes());
        $this->assertTrue($scheduling->assertBookable($this->branch, $last, 0, channel: 'pickup')->equalTo($last));
    }

    #[Test]
    public function delivery_keeps_its_last_slot_after_the_kitchen_closes(): void
    {
        // The kitchen finishes by 22:00 and the driver brings it 10 minutes later.
        $this->assertContains('22:00', $this->today('delivery', 10));
    }
}
