<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Application\Drivers\Fleets;
use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Role;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Providers\SmsSender;
use App\Events\PushRequested;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverCashEntry;
use App\Models\DriverShift;
use App\Models\FleetMember;
use App\Models\FleetPartner;
use App\Models\FleetShiftTarget;
use App\Models\SettlementStatement;
use App\Models\SupportChat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The logistics portal's redesign and the driver app's side of it (Dec 2026):
 * the side bar, the week of shifts, a driver asking to swap a shift or for a
 * day off, checking in, the company named in the driver app, cash handed to
 * the company, weekly statements, "Message TastyLife" and the search.
 */
final class FleetPortalRedesignTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();
        // Wednesday 16 December, 11:00 in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'UTC'));
        $this->admin = User::factory()->adminWith(AdminRole::SuperAdmin)->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: FleetPartner, 1: User} */
    private function fleet(string $name = 'Kin Express Logistics'): array
    {
        $city = City::query()->where('is_default', true)->firstOrFail();
        $fleet = app(Fleets::class)->create(['name' => $name, 'city_id' => $city->public_id, 'contact_phone' => '+243810000077'], $this->admin);
        $login = User::factory()->withRole(Role::FleetManager)->create();
        FleetMember::create(['fleet_partner_id' => $fleet->id, 'user_id' => $login->id, 'role' => FleetMember::OWNER]);

        return [$fleet, $login];
    }

    private function fleetDriver(FleetPartner $fleet): Driver
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $driver->forceFill(['managed_by' => 'fleet', 'fleet_partner_id' => $fleet->id])->save();

        return $driver->fresh();
    }

    private function book(User $owner, Driver $driver, string $localStart, int $hours): string
    {
        $start = Carbon::parse($localStart, 'Africa/Kinshasa');

        return (string) $this->actingAs($owner)->postJson('/api/v1/fleet/shifts', [
            'driver_id' => $driver->public_id, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHours($hours)->toIso8601String(),
        ])->assertCreated()->json('data.id');
    }

    #[Test]
    public function the_week_board_counts_drivers_planned_against_what_was_asked_per_slot(): void
    {
        [$fleet, $owner] = $this->fleet();
        $a = $this->fleetDriver($fleet);
        $b = $this->fleetDriver($fleet);
        // Thursday 17 December: three drivers wanted at dinner.
        foreach ([18, 19, 20, 21, 22] as $hour) {
            FleetShiftTarget::create(['fleet_partner_id' => $fleet->id, 'weekday' => 4, 'hour' => $hour, 'drivers_needed' => 3]);
        }
        $this->book($owner, $a, '2026-12-17 18:00', 5);
        $this->book($owner, $b, '2026-12-17 19:00', 3);

        $week = $this->actingAs($owner)->getJson('/api/v1/fleet/shifts/week')->assertOk()
            ->assertJsonPath('data.week_start', '2026-12-14')
            ->assertJsonPath('data.days.2.today', true)
            ->assertJsonPath('data.rules.late_check_in_minutes', 10)
            ->assertJsonCount(2, 'data.people')
            ->json('data');

        $dinner = collect($week['days'][3]['slots'])->firstWhere('slot', 'dinner');
        $this->assertSame(3, $dinner['asked']);
        $this->assertSame(2, $dinner['planned']);
        $this->assertSame(1, $dinner['short']);
        $this->assertFalse($dinner['over']);
    }

    #[Test]
    public function copy_last_week_books_the_same_shifts_seven_days_on(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        // Monday of this week, already past, and Thursday of this week.
        DriverShift::create(['fleet_partner_id' => $fleet->id, 'driver_id' => $driver->id, 'status' => 'booked',
            'starts_at' => Carbon::parse('2026-12-14 17:00', 'UTC'), 'ends_at' => Carbon::parse('2026-12-14 21:00', 'UTC'), 'created_by' => $owner->id]);
        $this->book($owner, $driver, '2026-12-17 11:00', 4);

        $this->actingAs($owner)->postJson('/api/v1/fleet/shifts/copy-week', ['start' => '2026-12-21'])->assertOk()
            ->assertJsonPath('data.copied', 2)
            ->assertJsonPath('data.skipped', 0);
        $this->assertSame(2, DriverShift::query()->where('driver_id', $driver->id)->where('starts_at', '>=', '2026-12-21')->count());

        // Doing it twice books nothing new: they would overlap.
        $this->actingAs($owner)->postJson('/api/v1/fleet/shifts/copy-week', ['start' => '2026-12-21'])->assertJsonPath('data.copied', 0);
    }

    #[Test]
    public function a_driver_asks_to_swap_a_shift_and_the_company_gives_it_to_someone_else(): void
    {
        Event::fake([PushRequested::class]);
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        $colleague = $this->fleetDriver($fleet);
        $shift = $this->book($owner, $driver, '2026-12-18 18:00', 4);

        $request = $this->actingAs($driver->user)->postJson('/api/v1/driver/shift-requests', ['kind' => 'swap', 'shift_id' => $shift, 'note' => 'Family wedding'])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        // Asking twice about the same shift is refused.
        $this->actingAs($driver->user)->postJson('/api/v1/driver/shift-requests', ['kind' => 'swap', 'shift_id' => $shift])->assertStatus(422);

        $this->actingAs($owner)->getJson('/api/v1/fleet/shifts/week?start=2026-12-14')->assertJsonCount(1, 'data.requests')
            ->assertJsonPath('data.requests.0.note', 'Family wedding');
        $this->actingAs($owner)->getJson('/api/v1/fleet/sidebar')->assertOk()->assertJsonPath('data.badges.shifts', 1);

        $this->actingAs($owner)->postJson("/api/v1/fleet/shift-requests/{$request}/decide", ['approve' => true, 'give_to' => $colleague->public_id])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame('cancelled', DriverShift::query()->where('public_id', $shift)->value('status'));
        $this->assertTrue(DriverShift::query()->where('driver_id', $colleague->id)->where('status', 'booked')->exists());
        Event::assertDispatched(PushRequested::class, fn (PushRequested $e): bool => $e->userId === (int) $driver->user_id && $e->message[1] === 'Your shift request was approved.');
        $this->actingAs($driver->user)->getJson('/api/v1/driver/shifts')->assertJsonPath('data.requests.0.status', 'approved');

        // Decided once only.
        $this->actingAs($owner)->postJson("/api/v1/fleet/shift-requests/{$request}/decide", ['approve' => false])->assertStatus(422);
    }

    #[Test]
    public function a_day_off_approved_cancels_that_days_shifts_and_a_declined_one_keeps_them(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        $friday = $this->book($owner, $driver, '2026-12-18 11:00', 4);
        $saturday = $this->book($owner, $driver, '2026-12-19 11:00', 4);

        $yes = $this->actingAs($driver->user)->postJson('/api/v1/driver/shift-requests', ['kind' => 'day_off', 'day' => '2026-12-18'])->assertCreated()->json('data.id');
        $no = $this->actingAs($driver->user)->postJson('/api/v1/driver/shift-requests', ['kind' => 'day_off', 'day' => '2026-12-19'])->assertCreated()->json('data.id');
        $this->actingAs($driver->user)->postJson('/api/v1/driver/shift-requests', ['kind' => 'day_off', 'day' => '2027-03-01'])->assertStatus(422);

        $this->actingAs($owner)->postJson("/api/v1/fleet/shift-requests/{$yes}/decide", ['approve' => true])->assertOk();
        $this->actingAs($owner)->postJson("/api/v1/fleet/shift-requests/{$no}/decide", ['approve' => false, 'note' => 'Busy Saturday'])->assertOk()
            ->assertJsonPath('data.decision_note', 'Busy Saturday');

        $this->assertSame('cancelled', DriverShift::query()->where('public_id', $friday)->value('status'));
        $this->assertSame('booked', DriverShift::query()->where('public_id', $saturday)->value('status'));
    }

    #[Test]
    public function another_companys_request_or_a_driver_with_no_company_gets_nothing(): void
    {
        [$fleet, $owner] = $this->fleet();
        [, $otherOwner] = $this->fleet('Rapide RDC');
        $driver = $this->fleetDriver($fleet);
        $shift = $this->book($owner, $driver, '2026-12-18 18:00', 4);
        $request = $this->actingAs($driver->user)->postJson('/api/v1/driver/shift-requests', ['kind' => 'swap', 'shift_id' => $shift])->json('data.id');

        $this->actingAs($otherOwner)->postJson("/api/v1/fleet/shift-requests/{$request}/decide", ['approve' => true])->assertNotFound();

        // A TastyLife driver asks TastyLife Logistics; a driver let go by every company asks nobody.
        $own = Driver::factory()->readyInGombe()->create();
        $this->actingAs($own->user)->postJson('/api/v1/driver/shift-requests', ['kind' => 'day_off', 'day' => '2026-12-18'])->assertCreated();
        $loose = Driver::factory()->readyInGombe()->create();
        $loose->forceFill(['managed_by' => 'unassigned'])->save();
        $this->actingAs($loose->user)->postJson('/api/v1/driver/shift-requests', ['kind' => 'day_off', 'day' => '2026-12-18'])->assertForbidden();
    }

    #[Test]
    public function going_online_during_a_shift_checks_the_driver_in_once(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        $shift = $this->book($owner, $driver, '2026-12-16 11:20', 4);

        // 11:05, fifteen minutes early at most: checked in.
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:05:00', 'UTC'));
        $this->actingAs($driver->user)->postJson('/api/v1/driver/availability', ['online' => true])->assertOk();
        $first = DriverShift::query()->where('public_id', $shift)->value('checked_in_at');
        $this->assertNotNull($first);

        Carbon::setTestNow(Carbon::parse('2026-12-16 11:00:00', 'UTC'));
        $this->actingAs($driver->user)->postJson('/api/v1/driver/availability', ['online' => false])->assertOk();
        $this->actingAs($driver->user)->postJson('/api/v1/driver/availability', ['online' => true])->assertOk();
        $this->assertEquals($first, DriverShift::query()->where('public_id', $shift)->value('checked_in_at'));
    }

    #[Test]
    public function the_driver_app_names_the_company_and_says_when_it_paused_the_driver(): void
    {
        Event::fake([PushRequested::class]);
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);

        $this->actingAs($driver->user)->getJson('/api/v1/driver/profile')->assertOk()
            ->assertJsonPath('data.company.name', 'Kin Express Logistics')
            ->assertJsonPath('data.company.phone', '+243810000077')
            ->assertJsonPath('data.company.paused', false);

        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/pause", ['reason' => 'No helmet'])->assertOk();
        $this->actingAs($driver->user)->getJson('/api/v1/driver/profile')
            ->assertJsonPath('data.company.paused', true)
            ->assertJsonPath('data.company.paused_reason', 'No helmet');
        Event::assertDispatched(PushRequested::class, fn (PushRequested $e): bool => $e->userId === (int) $driver->user_id
            && $e->message[1] === 'Your company paused you: :reason' && $e->replace['reason'] === 'No helmet');

        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/resume")->assertOk();
        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/release", ['reason' => 'Left'])->assertNoContent();
        Event::assertDispatched(PushRequested::class, fn (PushRequested $e): bool => $e->message[1] === 'You no longer work for :fleet.' && $e->replace['fleet'] === 'Kin Express Logistics');
        $this->actingAs($driver->user)->getJson('/api/v1/driver/profile')->assertJsonPath('data.company', null);
    }

    #[Test]
    public function a_company_driver_hands_cash_to_the_company_and_sees_it_recorded(): void
    {
        Event::fake([PushRequested::class]);
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        DriverCashEntry::create([
            'driver_id' => $driver->id, 'kind' => 'collected', 'amount_minor' => 5_000_000, 'currency' => 'CDF',
            'order_id' => Delivery::factory()->carriedBy($driver, DeliveryStage::Delivered)->create()->order_id,
            'occurred_at' => now(), 'created_at' => now(),
        ]);

        $this->actingAs($driver->user)->getJson('/api/v1/driver/cash')->assertOk()
            ->assertJsonPath('data.hand_in.to', 'company')
            ->assertJsonPath('data.hand_in.company.name', 'Kin Express Logistics');

        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/cash-hand-ins", ['amount_minor' => 3_000_000, 'currency' => 'CDF'],
            ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        $this->actingAs($driver->user)->getJson('/api/v1/driver/cash')
            ->assertJsonPath('data.recent_hand_ins.0.to', 'company')
            ->assertJsonPath('data.recent_hand_ins.0.amount_minor', 3_000_000);
        Event::assertDispatched(PushRequested::class, fn (PushRequested $e): bool => $e->userId === (int) $driver->user_id && $e->data['type'] === 'fleet.cash_received');

        // A TastyLife driver still hands in to TastyLife.
        $own = Driver::factory()->readyInGombe()->create();
        $this->actingAs($own->user)->getJson('/api/v1/driver/cash')->assertJsonPath('data.hand_in.to', 'tastylife');
    }

    #[Test]
    public function weekly_statements_show_deliveries_and_refunds_download_and_can_be_disputed(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        $statement = SettlementStatement::factory()->create([
            'party_type' => 'driver', 'restaurant_id' => null, 'driver_id' => $driver->id, 'city_id' => $fleet->getAttribute('city_id'),
            'period_start' => Carbon::parse('2026-12-07 00:00', 'UTC'), 'period_end' => Carbon::parse('2026-12-13 23:59', 'UTC'),
            'gross_minor' => 1_442_000_00, 'adjustments_minor' => -86_500_00, 'net_minor' => 1_355_500_00, 'status' => 'paid', 'paid_at' => now()->subDay(),
        ]);

        $this->actingAs($owner)->getJson('/api/v1/fleet/statements')->assertOk()
            ->assertJsonPath('data.0.week', '2026-12-07')
            ->assertJsonPath('data.0.fees_minor', 1_442_000_00)
            ->assertJsonPath('data.0.refunds_minor', -86_500_00)
            ->assertJsonPath('data.0.status', 'paid');

        $this->actingAs($owner)->getJson('/api/v1/fleet/statements/2026-12-07')->assertOk()
            ->assertJsonPath('data.net_minor', 1_355_500_00)
            ->assertJsonPath('data.by_driver.0.driver_id', $driver->public_id);
        $this->actingAs($owner)->getJson('/api/v1/fleet/statements/2026-11-30')->assertNotFound();
        $this->actingAs($owner)->get('/api/v1/fleet/statements/2026-12-07/download?format=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $csv = (string) $this->actingAs($owner)->get('/api/v1/fleet/statements/2026-12-07/download?format=csv')->assertOk()->getContent();
        $this->assertStringContainsString((string) $statement->getAttribute('number'), $csv);
        $this->actingAs($owner)->get('/api/v1/fleet/statements/all/download?format=csv')->assertOk();
        $this->actingAs($owner)->get('/api/v1/fleet/statements/2026-11-30/download?format=pdf')->assertNotFound();

        $this->actingAs($owner)->postJson('/api/v1/fleet/statements/2026-12-07/disagree', ['text' => 'Order TL-8752 was not our fault.'])->assertCreated();
        $chat = SupportChat::query()->where('user_id', $owner->id)->firstOrFail();
        $this->assertSame('payment', $chat->getAttribute('topic'));
    }

    #[Test]
    public function message_tastylife_opens_a_support_chat_that_names_the_company(): void
    {
        [, $owner] = $this->fleet();

        $this->actingAs($owner)->getJson('/api/v1/fleet/support')->assertOk()->assertJsonPath('data', null);
        $this->actingAs($owner)->postJson('/api/v1/fleet/support/messages', ['body' => 'We need two more drivers approved.'])->assertCreated()
            ->assertJsonPath('data.messages.0.author', 'customer');
        $body = (string) $this->actingAs($owner)->getJson('/api/v1/fleet/support')->json('data.messages.0.body');
        $this->assertStringStartsWith('[Kin Express Logistics]', $body);
    }

    #[Test]
    public function search_finds_the_companys_own_drivers_and_orders_only(): void
    {
        [$fleet, $owner] = $this->fleet();
        [$other] = $this->fleet('Rapide RDC');
        $driver = $this->fleetDriver($fleet);
        $driver->user->forceFill(['name' => 'Arnold Kasongo'])->save();
        $stranger = $this->fleetDriver($other);
        $stranger->user->forceFill(['name' => 'Arnold Mbuyi'])->save();

        $this->actingAs($owner)->getJson('/api/v1/fleet/search?q=arnold')->assertOk()
            ->assertJsonCount(1, 'data.drivers')
            ->assertJsonPath('data.drivers.0.name', 'Arnold Kasongo');
    }

    #[Test]
    public function the_company_keeps_notes_on_its_driver_and_sees_the_drivers_week(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        Delivery::factory()->carriedBy($driver, DeliveryStage::Delivered)->create(['delivered_at' => now()->subHour()]);

        $this->actingAs($owner)->postJson("/api/v1/fleet/drivers/{$driver->public_id}/notes", ['body' => 'Good with big orders.'])->assertCreated()
            ->assertJsonPath('data.0.body', 'Good with big orders.');

        $this->actingAs($owner)->getJson("/api/v1/fleet/drivers/{$driver->public_id}/detail")->assertOk()
            ->assertJsonPath('data.week.deliveries', 1)
            ->assertJsonPath('data.notes.0.body', 'Good with big orders.');

        [, $otherOwner] = $this->fleet('Rapide RDC');
        $this->actingAs($otherOwner)->getJson("/api/v1/fleet/drivers/{$driver->public_id}/detail")->assertNotFound();
    }

    #[Test]
    public function the_live_board_adds_planned_drivers_cash_and_today_by_the_hour(): void
    {
        [$fleet, $owner] = $this->fleet();
        $driver = $this->fleetDriver($fleet);
        Delivery::factory()->carriedBy($driver, DeliveryStage::Delivered)->create(['delivered_at' => now()->subMinutes(30)]);

        $live = $this->actingAs($owner)->getJson('/api/v1/fleet/live')->assertOk()->json('data.extra');
        $this->assertSame(12, count($live['hourly_delivered']));
        $this->assertSame(1, array_sum($live['hourly_delivered']));
        $this->assertSame('CDF', $live['cash']['currency']);
    }

    #[Test]
    public function send_invite_texts_the_app_link_and_save_without_sending_does_not(): void
    {
        $sent = [];
        $this->app->instance(SmsSender::class, new class($sent) implements SmsSender
        {
            /** @param list<array{0: string, 1: string}> $sent */
            public function __construct(public array &$sent) {}

            public function send(string $e164Phone, string $message): array
            {
                $this->sent[] = [$e164Phone, $message];

                return ['delivered' => true, 'simulated' => false, 'provider' => 'test', 'reference' => null];
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'test';
            }
        });
        [, $owner] = $this->fleet();

        $saved = $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', [
            'name' => 'Trésor Kabeya', 'phone' => '+243815540193', 'vehicle_type' => 'moto', 'language' => 'fr',
        ])->assertCreated()->assertJsonPath('data.sms', 'not_sent')->json('data.invite.id');
        $this->assertSame([], $sent);

        $this->actingAs($owner)->postJson("/api/v1/fleet/driver-invites/{$saved}/send")->assertOk()->assertJsonPath('data.sms', 'sent');
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Kin Express Logistics', $sent[0][1]);

        $this->actingAs($owner)->postJson('/api/v1/fleet/driver-invites', [
            'name' => 'Gloire Mbala', 'phone' => '+243815540194', 'vehicle_type' => 'car', 'send_sms' => true,
        ])->assertCreated()->assertJsonPath('data.sms', 'sent');
        $this->assertCount(2, $sent);
    }

    #[Test]
    public function an_accountant_sees_the_money_but_not_the_drivers_and_one_owner_always_stays(): void
    {
        [$fleet, $owner] = $this->fleet();
        $this->actingAs($owner)->postJson('/api/v1/fleet/members', ['name' => 'Junior L.', 'email' => 'junior@kinexpress.test', 'role' => 'accountant'])->assertCreated();
        $accountant = User::query()->where('email', 'junior@kinexpress.test')->firstOrFail();

        $this->actingAs($accountant)->getJson('/api/v1/fleet/me')->assertOk()->assertJsonPath('data.role', 'accountant');
        $this->actingAs($accountant)->getJson('/api/v1/fleet/money')->assertOk();
        $this->actingAs($accountant)->getJson('/api/v1/fleet/statements')->assertOk();
        $this->actingAs($accountant)->getJson('/api/v1/fleet/drivers')->assertForbidden();
        $this->actingAs($accountant)->getJson('/api/v1/fleet/live')->assertForbidden();
        $this->actingAs($accountant)->getJson('/api/v1/fleet/members')->assertForbidden();

        $ownerMember = FleetMember::query()->where('user_id', $owner->id)->firstOrFail();
        $this->actingAs($owner)->patchJson("/api/v1/fleet/members/{$ownerMember->id}", ['role' => 'dispatcher'])->assertStatus(422);
        $member = FleetMember::query()->where('user_id', $accountant->id)->firstOrFail();
        $this->actingAs($owner)->patchJson("/api/v1/fleet/members/{$member->id}", ['role' => 'dispatcher'])->assertOk()->assertJsonPath('data.role', 'dispatcher');
        $this->actingAs($accountant)->getJson('/api/v1/fleet/drivers')->assertOk();
        $this->actingAs($accountant)->getJson('/api/v1/fleet/money')->assertForbidden();
    }
}
