<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Earnings\EarningsLedger;
use App\Application\Settlements\Commission;
use App\Application\Settlements\Reconciliation;
use App\Application\Settlements\SettlementGenerator;
use App\Domain\Payments\PaymentStatus;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SettlementAdjustment;
use App\Models\SettlementStatement;
use App\Models\SupportCase;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Commission, settlement statements, disputes and reconciliation
 * (audit G-110, G-123). Records only: there is no payment provider.
 */
final class SettlementsAndDisputesTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    private City $kinshasa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Wednesday 3 December; last week is Mon 24 Nov - Mon 1 Dec, Kinshasa time.
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
        $this->kinshasa = City::where('is_default', true)->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lastWeekOrder(int $subtotal = 1000000, string $day = '2026-11-26 12:00:00'): Order
    {
        Carbon::setTestNow(Carbon::parse($day, 'UTC'));
        $order = $this->deliveredOrder(['subtotal_centimes' => $subtotal, 'total_centimes' => $subtotal + 200000]);
        app(EarningsLedger::class)->recordFor(Delivery::where('order_id', $order->id)->firstOrFail());
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        return $order;
    }

    private function generate(): array
    {
        [$start, $end] = SettlementGenerator::lastWeek($this->kinshasa);

        return app(SettlementGenerator::class)->generate($this->kinshasa, $start, $end);
    }

    #[Test]
    public function the_weekly_statement_takes_commission_and_carries_adjustments(): void
    {
        app(Commission::class)->addRule($this->restaurant, 1500, 50000, 'CDF', CarbonImmutable::parse('2026-11-01'), $this->admin);
        $this->lastWeekOrder(1000000);
        $this->lastWeekOrder(2000000, '2026-11-28 12:00:00');
        SettlementAdjustment::create(['party_type' => 'restaurant', 'restaurant_id' => $this->restaurant->id, 'currency' => 'CDF',
            'amount_minor' => -100000, 'reason_code' => 'correction', 'note' => 'Broken bag', 'created_by' => $this->admin->id,
            'created_at' => Carbon::parse('2026-11-29 09:00:00', 'UTC')]);
        // One recorded after the period waits for the next statement.
        SettlementAdjustment::create(['party_type' => 'restaurant', 'restaurant_id' => $this->restaurant->id, 'currency' => 'CDF',
            'amount_minor' => 5000, 'reason_code' => 'bonus', 'note' => 'Later', 'created_by' => $this->admin->id]);

        $this->assertSame(['restaurants' => 1, 'drivers' => 2], $this->generate());

        $statement = SettlementStatement::where('party_type', 'restaurant')->firstOrFail();
        // 15% of 30,000 FC plus 500 FC on each order.
        $this->assertSame(3000000, $statement->gross_minor);
        $this->assertSame(450000 + 100000, $statement->commission_minor);
        $this->assertSame(-100000, $statement->adjustments_minor);
        $this->assertSame(3000000 - 550000 - 100000, $statement->net_minor);
        $this->assertSame(2, $statement->line_count);

        // Running again writes nothing twice.
        $this->assertSame(['restaurants' => 0, 'drivers' => 0], $this->generate());
        $this->assertSame(3, SettlementStatement::count());
        $this->assertNull(SettlementAdjustment::where('reason_code', 'bonus')->value('settlement_statement_id'));
    }

    #[Test]
    public function a_statement_says_which_of_its_orders_are_from_before_its_period(): void
    {
        // QA S1: a 29 Nov - 6 Dec statement held 505 orders, 412 of them
        // from November. They are settled now because no statement had them
        // (nothing is lost), and every screen and document says so.
        $this->lastWeekOrder(1000000);
        $early = $this->lastWeekOrder(400000, '2026-11-05 12:00:00');
        $this->lastWeekOrder(600000, '2026-11-10 12:00:00');

        $this->generate();
        $statement = SettlementStatement::where('party_type', 'restaurant')->firstOrFail();
        $this->assertSame(3, $statement->line_count);

        $shown = $this->actingAs($this->owner)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/statements")->assertOk()->json('data.0.earlier');
        $this->assertSame(2, $shown['line_count']);
        $this->assertSame(1000000, $shown['gross_minor']);
        // Delivered five minutes before the time the order was made.
        $this->assertSame(Carbon::parse('2026-11-05 11:55:00', 'UTC')->toIso8601String(), $shown['earliest_at']);

        $lines = $this->actingAs($this->admin)->getJson("/api/v1/admin/statements/{$statement->public_id}")->assertOk()->json('data.lines');
        $flags = array_column($lines, 'before_period', 'reference');
        $this->assertTrue($flags[$early->reference]);
        $this->assertSame(1, count(array_filter($flags, fn (bool $f): bool => ! $f)));

        $csv = (string) $this->actingAs($this->admin)->get("/api/v1/admin/statements/{$statement->public_id}/download?format=csv")->assertOk()->getContent();
        $this->assertStringContainsString('before_period', $csv);
        $this->assertStringContainsString($early->reference.',', $csv);
        $this->assertSame(2, substr_count($csv, ',yes'));
    }

    #[Test]
    public function a_restaurant_goes_live_only_with_a_commission_and_the_console_warns_of_those_without(): void
    {
        // QA S2: "0 FC on 52 438 750 FC of food" - no restaurant had a rule.
        $this->restaurant->forceFill(['status' => 'active'])->save();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/dashboard/summary')->assertOk()
            ->assertJsonPath('data.queues.restaurants_without_commission', 1);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurants?missing_commission=1')->assertOk()
            ->assertJsonPath('data.0.id', $this->restaurant->public_id)
            ->assertJsonPath('data.0.has_commission', false);

        $this->restaurant->forceFill(['status' => 'suspended'])->save();
        $back = fn () => $this->actingAs($this->admin)->postJson("/api/v1/admin/restaurants/{$this->restaurant->public_id}/status", ['status' => 'active'], ['Idempotency-Key' => (string) Str::uuid()]);
        $back()->assertStatus(422)->assertJsonPath('error.details.missing', ['commission']);
        $this->assertSame('suspended', $this->restaurant->fresh()?->status->value);

        app(Commission::class)->addRule($this->restaurant, 1500, 0, 'CDF', CarbonImmutable::parse('2026-11-01'), $this->admin);
        $back()->assertOk()->assertJsonPath('data.status', 'active');

        $this->actingAs($this->admin)->getJson('/api/v1/admin/dashboard/summary')->assertOk()
            ->assertJsonPath('data.queues.restaurants_without_commission', 0);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurants?missing_commission=1')->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[Test]
    public function an_order_in_dollars_gets_its_own_statement(): void
    {
        $this->lastWeekOrder();
        $usd = $this->lastWeekOrder();
        $usd->forceFill(['currency' => 'USD', 'subtotal_centimes' => 1000, 'total_centimes' => 1200])->save();

        $this->generate();

        $this->assertEqualsCanonicalizing(['CDF', 'USD'],
            SettlementStatement::where('party_type', 'restaurant')->pluck('currency')->all());
        $this->assertSame(1000, SettlementStatement::where('party_type', 'restaurant')->where('currency', 'USD')->value('gross_minor'));
    }

    #[Test]
    public function commission_rules_follow_one_another(): void
    {
        $commission = app(Commission::class);
        $commission->addRule($this->restaurant, 1000, 0, 'CDF', CarbonImmutable::parse('2026-10-01'), $this->admin);
        $commission->addRule($this->restaurant, 2000, 0, 'CDF', CarbonImmutable::parse('2026-11-27'), $this->admin);

        $this->assertSame(1000, $commission->ruleAt($this->restaurant->id, CarbonImmutable::parse('2026-11-26'))->percent_bps);
        $this->assertSame(2000, $commission->ruleAt($this->restaurant->id, CarbonImmutable::parse('2026-11-28'))->percent_bps);

        // Not before a rule that already exists.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/restaurants/{$this->restaurant->public_id}/commission", [
            'percent_bps' => 500, 'fixed_minor' => 0, 'currency' => 'CDF', 'effective_from' => '2026-11-01',
        ], ['Idempotency-Key' => 'c-1'])->assertStatus(422);
    }

    #[Test]
    public function the_owner_downloads_their_statement_and_the_admin_marks_it_paid_once(): void
    {
        $this->lastWeekOrder();
        $this->generate();
        $statement = SettlementStatement::where('party_type', 'restaurant')->firstOrFail();

        $this->actingAs($this->owner)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/statements")
            ->assertOk()->assertJsonPath('data.0.net_minor', 1000000)->assertJsonPath('data.0.currency', 'CDF')
            // Everything is from the period (QA S1).
            ->assertJsonPath('data.0.earlier', null);

        $pdf = $this->actingAs($this->owner)->get("/api/v1/owner/statements/{$statement->public_id}/download?format=pdf");
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', (string) $pdf->getContent());
        $this->assertStringContainsString('%%EOF', (string) $pdf->getContent());

        $csv = $this->actingAs($this->owner)->get("/api/v1/owner/statements/{$statement->public_id}/download?format=csv");
        $csv->assertOk();
        $this->assertStringContainsString('net_minor', (string) $csv->getContent());
        $this->assertStringContainsString(',1000000,CDF', (string) $csv->getContent());

        // Another owner and kitchen staff see nothing of it.
        $this->actingAs(User::factory()->owner()->create())->getJson("/api/v1/owner/statements/{$statement->public_id}")->assertNotFound();

        $this->actingAs($this->admin)->postJson("/api/v1/admin/statements/{$statement->public_id}/paid", ['payment_reference' => 'BANK-77'],
            ['Idempotency-Key' => 'p-1'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/statements/{$statement->public_id}/paid", ['payment_reference' => 'BANK-78'],
            ['Idempotency-Key' => 'p-2'])->assertStatus(409)->assertJsonPath('error.code', 'STATEMENT_ALREADY_PAID');
    }

    #[Test]
    public function a_restaurant_name_cannot_become_a_spreadsheet_formula(): void
    {
        // Review L10: the name comes from the public application form.
        $this->restaurant->forceFill(['name' => '=HYPERLINK("http://evil.test","Open")'])->save();
        $this->lastWeekOrder();
        $this->generate();
        $statement = SettlementStatement::where('party_type', 'restaurant')->firstOrFail();

        $csv = (string) $this->actingAs($this->admin)->get("/api/v1/admin/statements/{$statement->public_id}/download?format=csv")
            ->assertOk()->getContent();

        $rows = array_map(str_getcsv(...), explode("\n", trim($csv)));
        $this->assertSame("'=HYPERLINK(\"http://evil.test\",\"Open\")", $rows[1][1]);
        // Amounts stay numbers.
        $this->assertStringContainsString(',1000000,CDF', $csv);
    }

    #[Test]
    public function the_scheduled_command_settles_last_week(): void
    {
        $this->lastWeekOrder();
        $this->artisan('settlements:generate')->assertSuccessful();
        $this->assertSame(1, SettlementStatement::where('party_type', 'restaurant')->count());
    }

    #[Test]
    public function a_customer_dispute_resolved_with_a_refund_reaches_the_restaurants_next_statement(): void
    {
        $order = $this->deliveredOrder();
        Payment::create(['order_id' => $order->id, 'customer_id' => $this->customer->id, 'provider' => 'demo', 'method' => 'mpesa', 'payer_last4' => '0001',
            'amount_centimes' => $order->total_centimes, 'currency' => 'CDF', 'status' => PaymentStatus::Succeeded, 'succeeded_at' => now()]);
        $user = $this->customerUser();

        $id = $this->actingAs($user)->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => 'missing_items', 'description' => 'No drink',
        ], ['Idempotency-Key' => 'd-1'])->assertCreated()->json('data.id');

        // One open dispute per order and party.
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", ['reason_code' => 'quality', 'description' => 'Cold'], ['Idempotency-Key' => 'd-2'])
            ->assertStatus(409);
        // A support case was opened for it.
        $this->assertSame(1, SupportCase::where('source', 'dispute')->count());

        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$id}/status", [
            'status' => 'resolved', 'resolution_code' => 'refund_customer', 'resolution_amount_minor' => 300000, 'note' => 'Drink missing',
        ], ['Idempotency-Key' => 'r-1'])->assertOk()->assertJsonPath('data.status', 'resolved');

        // Resolved is final.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$id}/status", ['status' => 'rejected'], ['Idempotency-Key' => 'r-2'])
            ->assertStatus(409);

        $this->assertSame(-300000, SettlementAdjustment::where('reason_code', 'dispute_refund')->value('amount_minor'));
        $this->assertNotNull(Payment::firstOrFail()->refund_required_at);
        $this->assertSame('resolved', SupportCase::where('source', 'dispute')->value('status'));

        $trail = $this->actingAs($this->admin)->getJson("/api/v1/admin/disputes/{$id}")->assertOk()->json('data.events');
        $this->assertSame(['opened', 'resolved'], array_column($trail, 'action'));
        $this->assertSame('No drink', $trail[0]['note']);

        // The restaurant sees it, in its own words for the reason.
        $this->actingAs($this->owner)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/disputes", ['Accept-Language' => 'fr'])
            ->assertOk()->assertJsonPath('data.0.reason', 'Articles manquants');
    }

    #[Test]
    public function the_restaurant_never_sees_internal_notes_or_the_customers_full_name(): void
    {
        // Review L5.
        $order = $this->deliveredOrder();
        $user = $this->customerUser();
        $user->forceFill(['name' => 'Amani Kabila Mbuyi'])->save();

        $id = $this->actingAs($user)->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => 'missing_items', 'description' => 'No drink',
        ], ['Idempotency-Key' => 'd-9'])->assertCreated()->json('data.id');

        // Internal unless the administrator says otherwise.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$id}/comments", ['note' => 'Customer flagged for refund abuse'])->assertCreated();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$id}/comments", ['note' => 'Please check the receipt', 'internal' => false])->assertCreated();

        $admin = $this->actingAs($this->admin)->getJson("/api/v1/admin/disputes/{$id}")->assertOk()->json('data.events');
        $this->assertSame([false, true, false], array_column($admin, 'internal'));
        $this->assertSame('Amani Kabila Mbuyi', $admin[0]['actor']);

        $owner = $this->actingAs($this->owner)->getJson("/api/v1/owner/disputes/{$id}")->assertOk();
        $this->assertSame(['No drink', 'Please check the receipt'], array_column($owner->json('data.events'), 'note'));
        $this->assertSame('Amani M.', $owner->json('data.events.0.actor'));
        $this->assertStringNotContainsString('refund abuse', (string) $owner->getContent());
        $this->assertStringNotContainsString('Kabila', (string) $owner->getContent());
    }

    #[Test]
    public function a_dispute_needs_a_finished_order_and_a_sensible_amount(): void
    {
        $live = Order::factory()->create(['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id]);
        $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$live->public_id}/disputes", ['reason_code' => 'quality', 'description' => 'Cold'], ['Idempotency-Key' => 'x'])
            ->assertStatus(409);

        $order = $this->deliveredOrder();
        $id = $this->actingAs($this->owner)->postJson("/api/v1/owner/orders/{$order->public_id}/disputes", ['reason_code' => 'commission_incorrect', 'description' => 'Charged 20% instead of 15%'], ['Idempotency-Key' => 'o-1'])
            ->assertCreated()->json('data.id');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$id}/status", [
            'status' => 'resolved', 'resolution_code' => 'credit_restaurant', 'resolution_amount_minor' => $order->total_centimes + 1,
        ], ['Idempotency-Key' => 'r-3'])->assertStatus(422);
        $this->assertSame('open', Dispute::firstOrFail()->status);
    }

    #[Test]
    public function the_daily_reconciliation_flags_what_does_not_agree(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $unpaid = $this->deliveredOrder();
        $cash = $this->deliveredOrder();
        $cash->forceFill(['cash_collected_centimes' => $cash->total_centimes])->save();
        $short = $this->deliveredOrder();
        Payment::create(['order_id' => $short->id, 'customer_id' => $this->customer->id, 'provider' => 'demo', 'method' => 'mpesa', 'payer_last4' => '0001',
            'amount_centimes' => $short->total_centimes - 100, 'currency' => 'CDF', 'status' => PaymentStatus::Succeeded, 'succeeded_at' => now()]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        $report = app(Reconciliation::class)->run($this->kinshasa, CarbonImmutable::parse('2026-12-02'));

        $this->assertSame(3, $report->orders_checked);
        $this->assertEqualsCanonicalizing(['not_paid', 'payment_amount_differs'], $report->mismatches()->pluck('code')->all());
        $this->assertSame(3, $report->totals['CDF']['orders_delivered']);
        $this->assertSame($cash->total_centimes, $report->totals['CDF']['cash_collected_minor']);

        // Run again: the day's report is replaced, not duplicated.
        $this->artisan('reconciliation:daily', ['--date' => '2026-12-02'])->assertSuccessful();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/reconciliation')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($unpaid->id, $report->mismatches()->where('code', 'not_paid')->value('order_id'));
    }
}
