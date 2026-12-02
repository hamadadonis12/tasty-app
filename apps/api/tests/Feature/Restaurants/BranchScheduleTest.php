<?php

declare(strict_types=1);

namespace Tests\Feature\Restaurants;

use App\Application\Restaurants\BranchSchedule;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Opening hours and the next-opening calculation.
 *
 * This is what "out of stock until next opening" resolves against, so getting
 * it wrong silently restocks an item at the wrong moment - or never. Every
 * case here is one an owner in Kinshasa can actually hit.
 *
 * Africa/Kinshasa is UTC+1 year round, with no daylight saving.
 */
final class BranchScheduleTest extends TestCase
{
    use RefreshDatabase;

    private BranchSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schedule = app(BranchSchedule::class);
    }

    /** Monday 2026-09-21 12:00 local (11:00 UTC). */
    private function freezeAtMondayNoon(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-21 11:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function branchOpenWeekdays(string $opens = '08:00:00', string $closes = '22:00:00'): Branch
    {
        $branch = Branch::factory()->create();

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, $opens, $closes)->create(['branch_id' => $branch->id]);
        }

        return $branch->fresh();
    }

    #[Test]
    public function a_branch_inside_its_trading_window_is_open(): void
    {
        $this->freezeAtMondayNoon();
        $branch = $this->branchOpenWeekdays();

        $this->assertTrue($this->schedule->isOpen($branch));
    }

    #[Test]
    public function a_branch_outside_its_trading_window_is_closed(): void
    {
        $this->freezeAtMondayNoon();

        // Dinner only. At noon local the kitchen is dark.
        $branch = $this->branchOpenWeekdays('18:00:00', '23:00:00');

        $this->assertFalse($this->schedule->isOpen($branch));
    }

    #[Test]
    public function opening_hours_are_read_in_the_branch_timezone_not_utc(): void
    {
        // 23:30 UTC on Monday is already 00:30 Tuesday in Kinshasa.
        Carbon::setTestNow(Carbon::parse('2026-09-21 23:30:00', 'UTC'));

        $branch = Branch::factory()->create();
        // Open Tuesday (weekday 1) in the small hours; closed Monday entirely.
        BranchHour::factory()->on(1, '00:00:00', '02:00:00')->create(['branch_id' => $branch->id]);

        // Reading this in UTC would call it Monday and report the branch shut.
        $this->assertTrue($this->schedule->isOpen($branch->fresh()));
    }

    #[Test]
    public function the_schedule_uses_the_branch_timezone_while_the_database_stays_in_utc(): void
    {
        /*
         * 23:30 UTC on Sunday is already 00:30 Monday in Kinshasa, so the UTC
         * date and the local date disagree. The two rules the system holds at
         * once are both exercised here: the database session is UTC, and the
         * schedule is read in the branch's own zone. Getting either backwards
         * shifts every opening by the offset - which in practice means a
         * branch reported shut while its kitchen is serving.
         */
        Carbon::setTestNow(Carbon::parse('2026-09-20 23:30:00', 'UTC')); // Sunday in UTC

        $this->assertSame('UTC', DB::selectOne(
            "select current_setting('TimeZone') as tz"
        )->tz);

        $branch = Branch::factory()->create(['timezone' => 'Africa/Kinshasa']);

        // Open Monday morning local. In UTC that window begins on Sunday.
        BranchHour::factory()->on(0, '00:00:00', '06:00:00')->create(['branch_id' => $branch->id]);

        $this->assertSame('Sunday', now()->format('l'));
        $this->assertSame('Monday', now()->setTimezone('Africa/Kinshasa')->format('l'));

        $this->assertTrue(
            $this->schedule->isOpen($branch->fresh()),
            'The branch is inside its Monday-morning local window even though UTC still says Sunday.'
        );
    }

    #[Test]
    public function a_branch_in_a_different_timezone_keeps_its_own_schedule(): void
    {
        // 07:00 UTC: 08:00 in Kinshasa, 10:00 in Nairobi.
        Carbon::setTestNow(Carbon::parse('2026-09-21 07:00:00', 'UTC'));

        $kinshasa = Branch::factory()->create(['timezone' => 'Africa/Kinshasa']);
        $nairobi = Branch::factory()->create(['timezone' => 'Africa/Nairobi']);

        foreach ([$kinshasa, $nairobi] as $branch) {
            BranchHour::factory()->on(0, '09:00:00', '17:00:00')->create(['branch_id' => $branch->id]);
        }

        // Same instant, same written hours, different answers - which is the
        // whole point of storing the zone per branch rather than assuming one.
        $this->assertFalse($this->schedule->isOpen($kinshasa->fresh()), 'Kinshasa is at 08:00, before opening.');
        $this->assertTrue($this->schedule->isOpen($nairobi->fresh()), 'Nairobi is at 10:00, already open.');
    }

    #[Test]
    public function the_next_opening_is_the_dinner_service_when_the_kitchen_closes_after_lunch(): void
    {
        // 15:00 local on Monday: lunch is over, dinner has not started.
        Carbon::setTestNow(Carbon::parse('2026-09-21 14:00:00', 'UTC'));

        $branch = Branch::factory()->create();
        BranchHour::factory()->on(0, '11:00:00', '15:00:00')->create(['branch_id' => $branch->id]);
        BranchHour::factory()->on(0, '18:00:00', '23:00:00')->create(['branch_id' => $branch->id]);

        $next = $this->schedule->nextOpeningAt($branch->fresh());

        $this->assertFalse($this->schedule->isOpen($branch->fresh()));
        // 18:00 local, still today - not tomorrow morning.
        $this->assertSame('2026-09-21 17:00', $next?->utc()->format('Y-m-d H:i'));
    }

    #[Test]
    public function the_next_opening_rolls_to_the_following_day_after_the_last_service(): void
    {
        // 23:00 local Monday, after closing.
        Carbon::setTestNow(Carbon::parse('2026-09-21 22:00:00', 'UTC'));
        $branch = $this->branchOpenWeekdays('08:00:00', '22:00:00');

        $next = $this->schedule->nextOpeningAt($branch);

        $this->assertSame('2026-09-22 07:00', $next?->utc()->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_closure_covering_the_next_opening_pushes_it_to_the_one_after(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-21 22:00:00', 'UTC')); // 23:00 local Monday
        $branch = $this->branchOpenWeekdays('08:00:00', '22:00:00');

        // Closed all of Tuesday local time.
        BranchClosure::factory()->create([
            'branch_id' => $branch->id,
            'starts_at' => Carbon::parse('2026-09-21 23:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2026-09-22 23:00:00', 'UTC'),
            'reason' => 'Deep clean',
        ]);

        $next = $this->schedule->nextOpeningAt($branch->fresh());

        // Wednesday morning, not Tuesday.
        $this->assertSame('2026-09-23 07:00', $next?->utc()->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_closure_that_ends_mid_service_reopens_the_branch_at_that_moment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-21 11:00:00', 'UTC')); // noon local
        $branch = $this->branchOpenWeekdays('08:00:00', '22:00:00');

        BranchClosure::factory()->create([
            'branch_id' => $branch->id,
            'starts_at' => Carbon::parse('2026-09-21 09:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2026-09-21 13:00:00', 'UTC'),
            'reason' => 'Power cut',
        ]);

        $this->assertFalse($this->schedule->isOpen($branch->fresh()));

        // The kitchen is already inside its trading window, so it reopens the
        // instant the closure lifts rather than waiting for tomorrow.
        $this->assertSame(
            '2026-09-21 13:00',
            $this->schedule->nextOpeningAt($branch->fresh())?->utc()->format('Y-m-d H:i')
        );
    }

    #[Test]
    public function an_indefinite_closure_has_no_next_opening(): void
    {
        $this->freezeAtMondayNoon();
        $branch = $this->branchOpenWeekdays();

        BranchClosure::factory()->indefinite()->create([
            'branch_id' => $branch->id,
            'starts_at' => now()->subHour(),
            'reason' => 'Flooded kitchen',
        ]);

        $this->assertFalse($this->schedule->isOpen($branch->fresh()));

        // Null, not a far-future guess. An item held "until next opening"
        // against an indefinitely closed branch must stay out of stock.
        $this->assertNull($this->schedule->nextOpeningAt($branch->fresh()));
    }

    #[Test]
    public function a_branch_with_no_hours_at_all_is_closed_and_has_no_next_opening(): void
    {
        $this->freezeAtMondayNoon();
        $branch = Branch::factory()->create();

        $this->assertFalse($this->schedule->isOpen($branch));
        $this->assertNull($this->schedule->nextOpeningAt($branch));
    }

    #[Test]
    public function a_branch_open_only_on_sunday_is_found_from_monday(): void
    {
        $this->freezeAtMondayNoon();

        $branch = Branch::factory()->create();
        BranchHour::factory()->on(6, '10:00:00', '16:00:00')->create(['branch_id' => $branch->id]);

        // Six days ahead - inside the 14-day horizon, so it must be found
        // rather than given up on after a day or two.
        $this->assertSame(
            '2026-09-27 09:00',
            $this->schedule->nextOpeningAt($branch->fresh())?->utc()->format('Y-m-d H:i')
        );
    }
}
