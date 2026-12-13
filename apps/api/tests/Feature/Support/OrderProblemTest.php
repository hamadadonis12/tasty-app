<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Domain\Payments\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Dispute;
use App\Models\DisputePhoto;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\RiskFlag;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Help from the order (package "After ordering", item 2): the lines and
 * photos of a problem, settled at once by the administrators' rules when it
 * is small and clear, a case for a person otherwise, every decision kept and
 * audited.
 */
final class OrderProblemTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $user;

    private Order $order;

    private OrderItem $fries;

    private OrderItem $chicken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('documents');
        $this->buildShop();

        $this->user = $this->customerUser();
        // Two earlier delivered orders: a customer with a history.
        $this->deliveredOrder();
        $this->deliveredOrder();
        $this->order = $this->deliveredOrder(['delivered_at' => now()->subHour()]);
        $this->fries = OrderItem::factory()->create(['order_id' => $this->order->id, 'name' => 'Fries', 'unit_price_centimes' => 300000, 'quantity' => 2, 'line_total_centimes' => 600000]);
        $this->chicken = OrderItem::factory()->create(['order_id' => $this->order->id, 'name' => 'Chicken', 'unit_price_centimes' => 1200000, 'quantity' => 1, 'line_total_centimes' => 1200000]);
    }

    /** @param  array<string, mixed>  $body */
    private function report(array $body, ?Order $order = null): TestResponse
    {
        // Every report says what happened (QA D7).
        $body += ['description' => 'It was not right'];

        return $this->actingAs($this->user)->post('/api/v1/customer/orders/'.($order ?? $this->order)->public_id.'/disputes', $body, ['Accept' => 'application/json']);
    }

    #[Test]
    public function the_order_names_its_lines_so_a_problem_can_point_at_them(): void
    {
        $this->actingAs($this->user)->getJson("/api/v1/customer/orders/{$this->order->public_id}")->assertOk()
            ->assertJsonPath('data.items.0.line_id', fn ($id) => in_array($id, [$this->fries->public_id, $this->chicken->public_id], true));
    }

    #[Test]
    public function a_missing_item_under_the_limit_is_made_good_in_points_at_once(): void
    {
        $response = $this->report([
            'reason_code' => 'missing_items',
            'items' => [['line_id' => $this->fries->public_id, 'quantity' => 1]],
            'description' => 'One portion was not in the bag',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.settled_automatically', true)
            ->assertJsonPath('data.items.0.name', 'Fries')
            ->assertJsonPath('data.items.0.value_minor', 300000)
            ->assertJsonPath('data.claimed_minor', 300000)
            ->assertJsonPath('data.result.outcome', 'points')
            ->assertJsonPath('data.result.points', 3000)
            ->assertJsonPath('data.result.amount_minor', 300000);
        $this->assertStringContainsString('3000', (string) $response->json('data.result.message'));

        // Points on the ledger, against the order; the restaurant charged on
        // its next statement; the case closed; everything audited.
        $entry = LoyaltyEntry::query()->where('reason', 'compensation')->firstOrFail();
        $this->assertSame(3000, (int) $entry->points);
        $this->assertSame($this->order->id, (int) $entry->order_id);
        $this->assertSame(-300000, (int) SettlementAdjustment::query()->where('reason_code', 'dispute_refund')->value('amount_minor'));

        $dispute = Dispute::query()->firstOrFail();
        $this->assertSame('credit_customer_points', $dispute->resolution_code);
        $this->assertSame('points', $dispute->auto_decision['outcome']);
        $this->assertNotEmpty($dispute->auto_decision['checks']);
        $this->assertTrue(AuditLog::query()->where('action', 'dispute.auto_resolved')->exists());
        $this->assertDatabaseHas('support_cases', ['dispute_id' => $dispute->id, 'status' => 'resolved']);

        // The points history says why, in words.
        $this->actingAs($this->user)->getJson('/api/v1/customer/loyalty/ledger')->assertOk()
            ->assertJsonFragment(['reason' => 'compensation']);
    }

    #[Test]
    public function a_paid_mobile_money_order_is_refunded_when_the_rule_says_refund(): void
    {
        Payment::factory()->create(['order_id' => $this->order->id, 'status' => PaymentStatus::Succeeded, 'amount_centimes' => 1800000, 'purpose' => Payment::FOR_ORDER]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->putJson('/api/v1/admin/support/auto-resolution', [
            'reasons' => ['missing_items' => ['outcome' => 'refund']],
        ])->assertOk()->assertJsonPath('data.reasons.missing_items.outcome', 'refund');

        $this->report(['reason_code' => 'missing_items', 'items' => [['line_id' => $this->fries->public_id, 'quantity' => 2]]])
            ->assertCreated()
            ->assertJsonPath('data.result.outcome', 'refund')
            ->assertJsonPath('data.result.points', null)
            ->assertJsonPath('data.resolution_code', 'refund_customer');

        $this->assertNotNull(Payment::query()->where('order_id', $this->order->id)->value('refund_required_at'));
        $this->assertSame(0, LoyaltyEntry::query()->where('reason', 'compensation')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'settings.auto_resolution.changed')->exists());
    }

    #[Test]
    public function above_the_limit_it_becomes_a_case_for_a_person_with_a_time_to_expect_an_answer(): void
    {
        $this->report([
            'reason_code' => 'missing_items',
            'items' => [['line_id' => $this->fries->public_id, 'quantity' => 2], ['line_id' => $this->chicken->public_id, 'quantity' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.result.outcome', 'case')
            ->assertJsonPath('data.result.amount_minor', null)
            ->assertJsonPath('data.result.respond_by', fn ($v) => is_string($v));

        $dispute = Dispute::query()->firstOrFail();
        $this->assertSame('over_the_limit', $dispute->auto_decision['stopped_by']);
        $this->assertSame(0, LoyaltyEntry::query()->where('reason', 'compensation')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'dispute.auto_declined')->exists());
    }

    #[Test]
    public function a_wrong_item_needs_a_photo_and_the_photo_is_cleaned_encrypted_and_linked_for_minutes(): void
    {
        $this->report(['reason_code' => 'wrong_items', 'items' => [['line_id' => $this->fries->public_id, 'quantity' => 1]]])
            ->assertCreated()->assertJsonPath('data.result.outcome', 'case');
        $this->assertSame('photo_needed', Dispute::query()->firstOrFail()->auto_decision['stopped_by']);

        $second = $this->deliveredOrder(['delivered_at' => now()->subHour()]);
        $line = OrderItem::factory()->create(['order_id' => $second->id, 'name' => 'Soda', 'quantity' => 1, 'line_total_centimes' => 200000]);

        $response = $this->report([
            'reason_code' => 'wrong_items',
            'items' => [['line_id' => $line->public_id, 'quantity' => 1]],
            'photos' => [UploadedFile::fake()->image('bag.jpg', 2000, 1500)],
        ], $second)->assertCreated()
            ->assertJsonPath('data.result.outcome', 'points')
            ->assertJsonCount(1, 'data.photos');

        $photo = DisputePhoto::query()->firstOrFail();
        $this->assertSame(1600, $photo->getAttribute('width'));
        $stored = (string) Storage::disk('documents')->get((string) $photo->path);
        $this->assertStringNotContainsString('JFIF', $stored);

        // The customer's link opens the photo; a link without its signature does not.
        $url = (string) $response->json('data.photos.0.url');
        $path = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get((string) parse_url($url, PHP_URL_PATH))->assertForbidden();

        // Support sees it through the console, and the view is audited.
        $admin = User::factory()->admin()->create();
        $disputeId = (string) $response->json('data.id');
        $this->actingAs($admin)->getJson("/api/v1/admin/disputes/{$disputeId}")->assertOk()
            ->assertJsonPath('data.photos.0.id', $photo->public_id)
            ->assertJsonPath('data.auto_decision.outcome', 'points');
        $this->actingAs($admin)->get("/api/v1/admin/disputes/{$disputeId}/photos/{$photo->public_id}")->assertOk();
        $this->assertTrue(AuditLog::query()->where('action', 'dispute.photo_viewed')->exists());
    }

    #[Test]
    public function a_file_that_is_not_a_photo_is_refused(): void
    {
        $this->report([
            'reason_code' => 'quality',
            'photos' => [UploadedFile::fake()->createWithContent('bag.jpg', '<?php echo 1;')],
        ])->assertStatus(422);
    }

    #[Test]
    public function one_automatic_settlement_a_day_then_a_person_decides(): void
    {
        $this->report(['reason_code' => 'missing_items', 'items' => [['line_id' => $this->fries->public_id, 'quantity' => 1]]])
            ->assertJsonPath('data.result.outcome', 'points');

        $second = $this->deliveredOrder(['delivered_at' => now()->subHour()]);
        $line = OrderItem::factory()->create(['order_id' => $second->id, 'quantity' => 1, 'line_total_centimes' => 200000]);
        $this->report(['reason_code' => 'missing_items', 'items' => [['line_id' => $line->public_id, 'quantity' => 1]]], $second)
            ->assertJsonPath('data.result.outcome', 'case');

        $this->assertSame('daily_limit', Dispute::query()->latest('id')->firstOrFail()->auto_decision['stopped_by']);
    }

    #[Test]
    public function a_flagged_customer_or_a_new_one_is_never_settled_automatically(): void
    {
        RiskFlag::factory()->create(['customer_id' => $this->customer->id, 'status' => 'open']);
        $this->report(['reason_code' => 'missing_items', 'items' => [['line_id' => $this->fries->public_id, 'quantity' => 1]]])
            ->assertJsonPath('data.result.outcome', 'case');
        $this->assertSame('customer_flagged', Dispute::query()->firstOrFail()->auto_decision['stopped_by']);

        $newcomer = User::factory()->create();
        $customer = Customer::factory()->create(['user_id' => $newcomer->id, 'phone' => '+243850000077']);
        $order = $this->deliveredOrder(['delivered_at' => now()->subHour()], customer: $customer);
        $line = OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'line_total_centimes' => 200000]);
        $this->actingAs($newcomer)->post("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => 'missing_items', 'description' => '1 × Fries', 'items' => [['line_id' => $line->public_id, 'quantity' => 1]],
        ], ['Accept' => 'application/json'])->assertJsonPath('data.result.outcome', 'case');
        $this->assertSame('new_customer', Dispute::query()->latest('id')->firstOrFail()->auto_decision['stopped_by']);
    }

    #[Test]
    public function many_problems_in_a_month_flag_the_customer_for_the_risk_team(): void
    {
        foreach (range(1, 4) as $n) {
            $order = $this->deliveredOrder(['delivered_at' => now()->subHour()]);
            $line = OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'line_total_centimes' => 100000]);
            $this->report(['reason_code' => 'quality', 'items' => [['line_id' => $line->public_id, 'quantity' => 1]]], $order)->assertCreated();
        }

        $flag = RiskFlag::query()->where('rule', 'repeated_claims')->firstOrFail();
        $this->assertSame($this->customer->id, (int) $flag->customer_id);
        $this->assertSame('open', $flag->status);
    }

    #[Test]
    public function the_lines_must_be_from_the_order_and_no_more_than_were_ordered(): void
    {
        $this->report(['reason_code' => 'missing_items', 'items' => [['line_id' => $this->fries->public_id, 'quantity' => 3]]])->assertStatus(422);

        $other = $this->deliveredOrder();
        $foreign = OrderItem::factory()->create(['order_id' => $other->id]);
        $this->report(['reason_code' => 'missing_items', 'items' => [['line_id' => $foreign->public_id, 'quantity' => 1]]])->assertStatus(422);

        $this->assertSame(0, Dispute::query()->count());

        // Without lines (an older app) it is still taken, for a person.
        $this->report(['reason_code' => 'missing_items'])->assertCreated()->assertJsonPath('data.result.outcome', 'case');
        $this->assertSame('no_amount', Dispute::query()->firstOrFail()->auto_decision['stopped_by']);
    }

    #[Test]
    public function the_switch_off_sends_everything_to_a_person(): void
    {
        $this->actingAs(User::factory()->admin()->create())->putJson('/api/v1/admin/support/auto-resolution', ['enabled' => false])->assertOk();

        $this->report(['reason_code' => 'missing_items', 'items' => [['line_id' => $this->fries->public_id, 'quantity' => 1]]])
            ->assertJsonPath('data.result.outcome', 'case');
        $this->assertSame('switched_off', Dispute::query()->firstOrFail()->auto_decision['stopped_by']);

        // Not for a customer or a restaurant.
        $this->actingAs($this->user)->getJson('/api/v1/admin/support/auto-resolution')->assertForbidden();
    }

    #[Test]
    public function my_cases_list_and_detail_show_the_lines_photos_and_outcome(): void
    {
        $id = $this->report(['reason_code' => 'missing_items', 'items' => [['line_id' => $this->fries->public_id, 'quantity' => 1]]])->json('data.id');

        $this->actingAs($this->user)->getJson('/api/v1/customer/disputes')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.order_id', $this->order->public_id)
            ->assertJsonPath('data.0.settled_automatically', true);
        $this->actingAs($this->user)->getJson("/api/v1/customer/disputes/{$id}")->assertOk()
            ->assertJsonPath('data.items.0.quantity', 1);

        $stranger = User::factory()->create();
        Customer::factory()->create(['user_id' => $stranger->id, 'phone' => '+243850000078']);
        $this->actingAs($stranger)->getJson("/api/v1/customer/disputes/{$id}")->assertNotFound();
    }

    #[Test]
    public function a_customer_hears_when_support_decides_their_case(): void
    {
        $id = $this->report(['reason_code' => 'not_delivered'])->assertJsonPath('data.result.outcome', 'case')->json('data.id');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson("/api/v1/admin/disputes/{$id}/status", ['status' => 'rejected', 'note' => 'Delivered with photo'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk();

        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->user->id]);
    }

    #[Test]
    public function photos_go_some_time_after_the_case_closed_never_while_open(): void
    {
        $second = $this->deliveredOrder(['delivered_at' => now()->subHour()]);
        $line = OrderItem::factory()->create(['order_id' => $second->id, 'quantity' => 1, 'line_total_centimes' => 200000]);
        $this->report(['reason_code' => 'quality', 'items' => [['line_id' => $line->public_id, 'quantity' => 1]], 'photos' => [UploadedFile::fake()->image('a.jpg')]], $second);
        $this->report(['reason_code' => 'wrong_items', 'items' => [['line_id' => $this->fries->public_id, 'quantity' => 1]], 'photos' => [UploadedFile::fake()->image('b.jpg')]]);

        // The second was settled automatically (closed); the first is open.
        Dispute::query()->whereNotNull('resolved_at')->update(['resolved_at' => now()->subDays(91)]);
        $this->artisan('disputes:prune-photos')->assertSuccessful();

        $this->assertSame(1, DisputePhoto::query()->whereNull('path')->count());
        $this->assertSame(1, DisputePhoto::query()->whereNotNull('path')->count());
    }
}
