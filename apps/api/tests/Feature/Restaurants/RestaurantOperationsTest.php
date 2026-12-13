<?php

declare(strict_types=1);

namespace Tests\Feature\Restaurants;

use App\Application\Customers\CartValidator;
use App\Application\Customers\CatalogueCache;
use App\Models\AuditLog;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use App\Models\BranchSpecialDay;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Restaurant ops, items 1 and 2 (docs/product/restaurant-ops-research.md):
 * hours per channel, special days, closures that reopen by themselves, busy
 * mode and pausing - from the owner portal's endpoints to what customers see.
 */
final class RestaurantOperationsTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Thursday 3 December 2026, 10:00 in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->buildShop();
        $this->week('all', '09:00', '22:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function week(string $channel, string $opens, string $closes): void
    {
        BranchHour::where('branch_id', $this->branch->id)->where('channel', $channel)->delete();
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, $opens.':00', $closes.':00')->create(['branch_id' => $this->branch->id, 'channel' => $channel]);
        }
    }

    private function menu(): TestResponse
    {
        app(CatalogueCache::class)->bump();

        return $this->getJson("/api/v1/customer/branches/{$this->branch->public_id}/menu?lat=".self::HOME[0].'&lng='.self::HOME[1])->assertOk();
    }

    private function owner(): self
    {
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid());

        return $this;
    }

    private function url(string $path): string
    {
        return "/api/v1/owner/branches/{$this->branch->public_id}/{$path}";
    }

    // --- Hours per channel ------------------------------------------------------

    #[Test]
    public function delivery_can_close_earlier_than_pickup_and_the_customer_sees_both(): void
    {
        $this->owner()->putJson($this->url('hours'), [
            'channel' => 'delivery',
            'hours' => collect(range(0, 6))->map(fn ($d) => ['weekday' => $d, 'opens_at' => '11:00', 'closes_at' => '21:00'])->all(),
        ])->assertOk()
            ->assertJsonCount(7, 'data.hours')
            ->assertJsonCount(7, 'data.delivery_hours')
            ->assertJsonCount(0, 'data.pickup_hours')
            ->assertJsonPath('data.open_for.delivery', false)
            ->assertJsonPath('data.open_for.pickup', true);

        // The general hours are unchanged for the app that only knows them;
        // the state is about delivering, which opens at 11:00.
        $this->menu()
            ->assertJsonPath('data.branch.opening_hours.0.opens', '09:00')
            ->assertJsonPath('data.branch.delivery_hours.0.opens', '11:00')
            ->assertJsonPath('data.branch.pickup_hours', [])
            ->assertJsonPath('data.branch.state.code', 'closed')
            ->assertJsonPath('data.branch.state.opens_at', '2026-12-03T10:00:00+00:00')
            ->assertJsonPath('data.branch.pickup_state.code', 'open');

        // A delivery basket is told the branch is closed; a pickup is fine.
        $line = [['item_id' => $this->dish->public_id, 'quantity' => 1]];
        $delivery = app(CartValidator::class)->validate($this->branch, $line, ...self::HOME);
        $pickup = app(CartValidator::class)->validate($this->branch, $line, null, null, fulfilment: CartValidator::PICKUP);
        $this->assertSame('branch_closed', $delivery['changes'][0]['type'] ?? null);
        $this->assertTrue($pickup['orderable']);
    }

    #[Test]
    public function saving_one_channel_leaves_the_others_alone(): void
    {
        $this->week('pickup', '12:00', '15:00');

        $this->owner()->putJson($this->url('hours'), [
            'hours' => [['weekday' => 0, 'opens_at' => '10:00', 'closes_at' => '14:00'], ['weekday' => 0, 'opens_at' => '18:00', 'closes_at' => '23:00']],
        ])->assertOk()->assertJsonCount(2, 'data.hours')->assertJsonCount(7, 'data.pickup_hours');

        $this->assertSame(2, BranchHour::where('branch_id', $this->branch->id)->where('channel', 'all')->count());
        $this->assertSame(7, BranchHour::where('branch_id', $this->branch->id)->where('channel', 'pickup')->count());
    }

    // --- Special days -------------------------------------------------------------

    #[Test]
    public function a_special_day_closes_the_branch_for_that_date_only(): void
    {
        $this->owner()->postJson($this->url('special-days'), [
            'date' => '2026-12-03', 'closed' => true, 'note' => 'Staff party',
        ])->assertCreated()->assertJsonPath('data.0.closed', true);

        $this->menu()
            ->assertJsonPath('data.branch.state.code', 'closed_today')
            ->assertJsonPath('data.branch.state.opens_at', '2026-12-04T08:00:00+00:00')
            ->assertJsonPath('data.branch.special_days.0.date', '2026-12-03')
            ->assertJsonPath('data.branch.special_days.0.closed', true);

        // Back to the week's hours: open again.
        $this->owner()->deleteJson($this->url('special-days/2026-12-03'))->assertOk()->assertJsonPath('data.deleted', 1);
        $this->menu()->assertJsonPath('data.branch.state.code', 'open');
        $this->assertSame(2, AuditLog::whereIn('action', ['branch.special_day_set', 'branch.special_day_removed'])->count());
    }

    #[Test]
    public function a_special_day_can_have_its_own_slots_and_be_for_one_channel(): void
    {
        // Pickup only from 14:00 today; delivery keeps the week's hours.
        $this->owner()->postJson($this->url('special-days'), [
            'date' => '2026-12-03', 'channel' => 'pickup', 'closed' => false,
            'slots' => [['opens_at' => '14:00', 'closes_at' => '16:00'], ['opens_at' => '19:00', 'closes_at' => '01:00']],
        ])->assertCreated()->assertJsonCount(2, 'data');

        $this->menu()
            ->assertJsonPath('data.branch.state.code', 'open')
            ->assertJsonPath('data.branch.pickup_state.code', 'closed')
            ->assertJsonPath('data.branch.pickup_state.opens_at', '2026-12-03T13:00:00+00:00');
    }

    #[Test]
    public function special_days_are_checked(): void
    {
        $this->owner()->postJson($this->url('special-days'), ['date' => '2026-12-01', 'closed' => true])->assertStatus(422);
        $this->owner()->postJson($this->url('special-days'), ['date' => '2026-12-05', 'closed' => false])->assertStatus(422);
        $this->owner()->postJson($this->url('special-days'), [
            'date' => '2026-12-05', 'closed' => false,
            'slots' => [['opens_at' => '10:00', 'closes_at' => '14:00'], ['opens_at' => '13:00', 'closes_at' => '18:00']],
        ])->assertStatus(422);
        // Combined reporting is read-only.
        $this->owner()->postJson('/api/v1/owner/branches/all/special-days', ['date' => '2026-12-05', 'closed' => true])->assertStatus(403);
        $this->assertSame(0, BranchSpecialDay::count());
    }

    // --- Closures that reopen by themselves --------------------------------------

    #[Test]
    public function a_temporary_closure_reopens_by_itself_and_the_end_is_recorded_once(): void
    {
        $this->owner()->postJson($this->url('closures'), ['reason' => 'Power cut', 'minutes' => 30])->assertCreated();
        $this->menu()->assertJsonPath('data.branch.state.code', 'paused');

        Carbon::setTestNow(Carbon::parse('2026-12-03 09:31:00', 'UTC'));
        $this->menu()->assertJsonPath('data.branch.state.code', 'open');

        $this->artisan('restaurants:operations')->assertSuccessful();
        $this->artisan('restaurants:operations')->assertSuccessful();

        $this->assertSame('expired', BranchClosure::sole()->getAttribute('ended_reason'));
        $this->assertSame(1, AuditLog::where('action', 'branch.reopened_automatically')->count());
    }

    // --- Busy mode and pausing ------------------------------------------------------

    #[Test]
    public function busy_by_default_lasts_until_the_service_ends_and_shows_a_countdown(): void
    {
        $this->owner()->putJson($this->url('busy'), ['extra_minutes' => 30])->assertOk()
            ->assertJsonPath('data.busy.extra_minutes', 30)
            // Until 22:00 local, the end of today's service.
            ->assertJsonPath('data.busy.until', '2026-12-03T21:00:00+00:00');

        $this->owner()->getJson($this->url('operations'))->assertOk()
            ->assertJsonPath('data.busy.seconds_left', 12 * 3600)
            ->assertJsonPath('data.busy_choices', [15, 30, 45])
            ->assertJsonPath('data.pause_choices', [15, 30, 60]);

        $this->menu()->assertJsonPath('data.branch.state.code', 'busy')->assertJsonPath('data.branch.state.extra_minutes', 30);
    }

    #[Test]
    public function busy_started_before_opening_lasts_until_closing_time_not_twelve_hours(): void
    {
        // Staging report, item 4: +15 at 07:51 on a branch open 09:00 to
        // 23:00 ended at 19:51. It must end at 23:00 local (22:00 UTC).
        $this->week('all', '09:00', '23:00');
        Carbon::setTestNow(Carbon::parse('2026-12-03 06:51:00', 'UTC'));

        $this->owner()->putJson($this->url('busy'), ['extra_minutes' => 15])->assertOk()
            ->assertJsonPath('data.busy.until', '2026-12-03T22:00:00+00:00');
    }

    #[Test]
    public function busy_on_a_service_past_midnight_ends_at_its_closing_time_tomorrow(): void
    {
        $this->week('all', '18:00', '02:00');
        // 23:30 local on Thursday: the service closes at 02:00 on Friday.
        Carbon::setTestNow(Carbon::parse('2026-12-03 22:30:00', 'UTC'));

        $this->owner()->putJson($this->url('busy'), ['extra_minutes' => 15])->assertOk()
            ->assertJsonPath('data.busy.until', '2026-12-04T01:00:00+00:00');

        // Still inside that service at 01:00 local on Friday: same end.
        Carbon::setTestNow(Carbon::parse('2026-12-04 00:00:00', 'UTC'));
        $this->owner()->putJson($this->url('busy'), ['extra_minutes' => 30])->assertOk()
            ->assertJsonPath('data.busy.until', '2026-12-04T01:00:00+00:00');
    }

    #[Test]
    public function busy_on_a_closed_day_is_refused_with_a_plain_message(): void
    {
        $this->owner()->postJson($this->url('special-days'), ['date' => '2026-12-03', 'closed' => true])->assertCreated();

        $this->owner()->putJson($this->url('busy'), ['extra_minutes' => 15])->assertStatus(422)
            ->assertJsonPath('error.details.extra_minutes.0', 'The branch has no more opening hours today, so there is no service to mark as busy.');
        $this->assertNull($this->branch->fresh()->getAttribute('busy_until'));
    }

    #[Test]
    public function busy_on_a_branch_open_round_the_clock_stops_a_day_later(): void
    {
        $this->week('all', '00:00', '00:00');

        $this->owner()->putJson($this->url('busy'), ['extra_minutes' => 15])->assertOk()
            ->assertJsonPath('data.busy.until', '2026-12-04T09:00:00+00:00');
    }

    #[Test]
    public function busy_mode_ends_by_itself_and_the_end_is_on_record(): void
    {
        $this->owner()->putJson($this->url('busy'), ['extra_minutes' => 15, 'for_minutes' => 30])->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-12-03 09:31:00', 'UTC'));
        $this->menu()->assertJsonPath('data.branch.state.code', 'open');

        $this->artisan('restaurants:operations')->assertSuccessful();
        $this->assertNull($this->branch->fresh()->getAttribute('busy_until'));
        $this->assertSame(1, AuditLog::where('action', 'branch.busy_expired')->count());
    }

    #[Test]
    public function a_pause_stops_orders_shows_when_it_ends_and_ends_by_itself(): void
    {
        $this->owner()->postJson($this->url('pause'), ['minutes' => 30])->assertCreated()
            ->assertJsonPath('data.pause.until', '2026-12-03T09:30:00+00:00')
            ->assertJsonPath('data.pause.seconds_left', 1800);

        $this->menu()
            ->assertJsonPath('data.branch.state.code', 'paused')
            ->assertJsonPath('data.branch.state.opens_at', '2026-12-03T09:30:00+00:00');

        $line = [['item_id' => $this->dish->public_id, 'quantity' => 1]];
        $this->assertFalse(app(CartValidator::class)->validate($this->branch, $line, ...self::HOME)['orderable']);

        Carbon::setTestNow(Carbon::parse('2026-12-03 09:30:00', 'UTC'));
        $this->menu()->assertJsonPath('data.branch.state.code', 'open');
        $this->assertTrue(app(CartValidator::class)->validate($this->branch, $line, ...self::HOME)['orderable']);

        $this->artisan('restaurants:operations')->assertSuccessful();
        $this->assertSame(1, AuditLog::where('action', 'branch.pause_expired')->count());
    }

    #[Test]
    public function pausing_for_the_rest_of_the_day_says_paused_until_tomorrows_opening(): void
    {
        $this->owner()->postJson($this->url('pause'), ['until' => 'end_of_day'])->assertCreated()
            ->assertJsonPath('data.pause.until', '2026-12-03T21:00:00+00:00');

        $this->menu()
            ->assertJsonPath('data.branch.state.code', 'paused')
            ->assertJsonPath('data.branch.state.opens_at', '2026-12-04T08:00:00+00:00');
    }

    #[Test]
    public function resuming_ends_the_pause_now_and_a_new_pause_replaces_the_old(): void
    {
        $this->owner()->postJson($this->url('pause'), ['minutes' => 60])->assertCreated();
        $this->owner()->postJson($this->url('pause'), ['minutes' => 15])->assertCreated()
            ->assertJsonPath('data.pause.until', '2026-12-03T09:15:00+00:00');
        $this->assertSame(1, BranchClosure::whereNull('ended_reason')->count());

        $this->owner()->deleteJson($this->url('pause'))->assertOk()->assertJsonPath('data.pause', null);
        $this->menu()->assertJsonPath('data.branch.state.code', 'open');
        $this->assertSame(2, BranchClosure::where('ended_reason', 'reopened')->count());
        $this->assertSame(1, AuditLog::where('action', 'branch.resumed')->count());
    }

    #[Test]
    public function only_the_offered_pause_lengths_are_accepted(): void
    {
        $this->owner()->postJson($this->url('pause'), ['minutes' => 45])->assertStatus(422);
        $this->owner()->postJson($this->url('pause'), [])->assertStatus(422);

        // Nothing left of today to pause.
        Carbon::setTestNow(Carbon::parse('2026-12-03 21:30:00', 'UTC'));
        $this->owner()->postJson($this->url('pause'), ['until' => 'end_of_day'])->assertStatus(422);
    }

    #[Test]
    public function kitchen_staff_without_the_hours_permission_cannot_pause(): void
    {
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id]);

        $this->actingAs($staff)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($this->url('pause'), ['minutes' => 15])->assertStatus(403);
    }

    #[Test]
    public function owners_writing_in_french_get_french_errors(): void
    {
        $this->owner()->withHeader('Accept-Language', 'fr')
            ->postJson($this->url('special-days'), ['date' => '2026-12-01', 'closed' => true])
            ->assertStatus(422)
            ->assertJsonPath('error.details.date.0', __('Choose a date from today to a year ahead.', [], 'fr'));

        $this->assertNotSame(
            'Choose a date from today to a year ahead.',
            __('Choose a date from today to a year ahead.', [], 'fr'),
        );
    }
}
