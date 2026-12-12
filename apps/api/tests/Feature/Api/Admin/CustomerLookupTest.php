<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Cities\CityDirectory;
use App\Application\Customers\AccountDeletion;
use App\Application\Customers\CustomerDirectory;
use App\Application\Customers\LoyaltyLedger;
use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\DeliveryFailure;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\RiskFlag;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Customer lookup and goodwill points (tracker G-129).
 */
final class CustomerLookupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create(['name' => 'Grace Ops']);
    }

    private function customer(array $attributes = []): Customer
    {
        $user = User::factory()->create(['phone' => $attributes['phone'] ?? null]);

        return Customer::factory()->create($attributes + ['user_id' => $user->id]);
    }

    private function give(Customer $customer, int $points, string $reason = 'Order arrived an hour late', ?string $key = null, ?string $code = 'late_order')
    {
        return $this->actingAs($this->admin)
            ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->postJson("/api/v1/admin/customers/{$customer->public_id}/goodwill", array_filter(
                ['points' => $points, 'reason' => $reason, 'reason_code' => $code],
                fn ($value): bool => $value !== null,
            ));
    }

    #[Test]
    public function support_finds_a_customer_by_phone_as_people_say_it_by_name_and_by_email(): void
    {
        $didier = $this->customer(['name' => 'Didier Mbuyi', 'phone' => '+243891234567', 'email' => 'didier@example.cd']);
        $this->customer(['name' => 'Someone Else']);

        foreach (['089 123 4567', 'mbuyi', 'DIDIER@example'] as $q) {
            $this->actingAs($this->admin)
                ->getJson('/api/v1/admin/customers?q='.urlencode($q))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $didier->public_id)
                ->assertJsonPath('data.0.status', 'active')
                // A list shows only enough to tell people apart (NF-169).
                ->assertJsonPath('data.0.phone', '••••••••4567')
                ->assertJsonPath('data.0.email', 'd•••@example.cd');
        }

        // A wildcard is searched for literally.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?q='.urlencode('%%%'))->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function the_list_is_a_search_never_everyone_page_by_page(): void
    {
        $this->customer(['name' => 'Didier Mbuyi', 'phone' => '+243891234567']);
        $this->customer(['name' => 'Grace Kabila', 'phone' => '+243811112222']);

        // No search, or too short a one: refused, not every phone and email.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers')->assertUnprocessable()
            ->assertJsonPath('error.details.q.0', 'Type at least 3 characters of a name, an email or a phone number.');
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?q=di')->assertUnprocessable();

        // A number is looked up whole and exactly (review M3): the country
        // code, or part of a number, finds nobody.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?q=243')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?q=891234')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?q='.urlencode('089 123 4567'))->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function suspended_customers_can_be_listed_apart(): void
    {
        $stopped = $this->customer(['name' => 'Stopped']);
        $stopped->user->suspend('Fraud', $this->admin);
        $this->customer(['name' => 'Fine']);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/customers?status=suspended')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'suspended');
    }

    #[Test]
    public function the_full_email_is_on_the_customers_own_page_and_viewing_it_is_audited(): void
    {
        // PR #60 review, NF-169. The phone number stays masked: "Show
        // number" asks for it (PhoneRevealTest).
        $didier = $this->customer(['name' => 'Didier Mbuyi', 'phone' => '+243891234567', 'email' => 'didier@example.cd']);

        foreach (range(1, 3) as $_) {
            $page = $this->actingAs($this->admin)->getJson("/api/v1/admin/customers/{$didier->public_id}")
                ->assertOk()
                ->assertJsonPath('data.phone', '••••••••4567')
                ->assertJsonPath('data.email', 'didier@example.cd');
            $this->assertStringNotContainsString('891234567', (string) $page->getContent());
        }

        // Once per administrator and customer, not on every reload.
        $viewed = AuditLog::where('action', 'customer.contact_viewed')->sole();
        $this->assertSame($this->admin->id, (int) $viewed->actor_id);
        $this->assertSame($didier->id, (int) $viewed->subject_id);

        $this->travel(11)->minutes();
        $this->actingAs($this->admin)->getJson("/api/v1/admin/customers/{$didier->public_id}")->assertOk();
        $this->assertSame(2, AuditLog::where('action', 'customer.contact_viewed')->count());
    }

    #[Test]
    public function nf169_the_account_search_masks_customers_and_matches_their_phone_only_whole(): void
    {
        $didier = $this->customer(['name' => 'Didier Mbuyi', 'phone' => '+243891234567', 'email' => 'didier@example.cd']);
        $didier->user->forceFill(['phone' => '+243891234567', 'email' => 'didier@example.cd'])->save();
        $didier->user->assignRole('customer');
        $owner = User::factory()->owner()->create(['name' => 'Owner Kasa', 'phone' => '+243811112222', 'email' => 'owner@burgerlab.test']);

        // Part of a customer's number finds nobody: with the last digits
        // shown, it would let anyone rebuild the number a digit at a time.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/accounts?search=2438912')->assertOk()->assertJsonCount(0, 'data');

        // The whole number finds them, masked.
        $found = $this->actingAs($this->admin)->getJson('/api/v1/admin/accounts?search='.urlencode('+243891234567'))->assertOk();
        $this->assertSame([$didier->user->public_id], array_column($found->json('data'), 'id'));
        $found->assertJsonPath('data.0.phone', '••••••••4567')
            ->assertJsonPath('data.0.email', 'd•••@example.cd')
            ->assertJsonPath('data.0.contact_masked', true);
        $this->assertStringNotContainsString('891234567', (string) $found->getContent());
        $this->assertStringNotContainsString('didier@', (string) $found->getContent());

        // By name too, still masked.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/accounts?search=didier')
            ->assertOk()->assertJsonPath('data.0.phone', '••••••••4567');

        // Staff are shown in full. Their number too is stored encrypted
        // (G-71), so it is matched whole: part of it finds nobody.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/accounts?search=1111222')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin)->getJson('/api/v1/admin/accounts?search='.urlencode('+243811112222'))->assertOk()
            ->assertJsonPath('data.0.id', $owner->public_id)
            ->assertJsonPath('data.0.phone', '+243811112222')
            ->assertJsonPath('data.0.email', 'owner@burgerlab.test')
            ->assertJsonPath('data.0.contact_masked', false);

        $this->assertSame(0, AuditLog::where('action', 'customer.contact_viewed')->count());
    }

    #[Test]
    public function nf169_risk_flags_show_the_customers_number_masked_with_a_way_to_their_page(): void
    {
        $didier = $this->customer(['name' => 'Didier Mbuyi', 'phone' => '+243891234567']);
        RiskFlag::create([
            'rule' => 'cancellations', 'subject_type' => 'customer', 'subject_key' => 'customer:'.$didier->id,
            'customer_id' => $didier->id, 'status' => 'open',
        ]);

        $list = $this->actingAs($this->admin)->getJson('/api/v1/admin/risk/flags')->assertOk()
            ->assertJsonPath('data.0.customer.phone', '••••••••4567')
            ->assertJsonPath('data.0.customer.id', $didier->public_id);
        $this->assertStringNotContainsString('891234567', (string) $list->getContent());
        $this->assertSame(0, AuditLog::where('action', 'customer.contact_viewed')->count());
    }

    #[Test]
    public function nf169_a_failed_delivery_shows_the_number_masked_in_the_list_and_on_its_own_page(): void
    {
        $didier = $this->customer(['name' => 'Didier Mbuyi', 'phone' => '+243891234567']);
        $order = Order::factory()->create(['customer_id' => $didier->id]);
        $delivery = Delivery::query()->create([
            'order_id' => $order->id, 'stage' => 'offerPending', 'branch_h3' => '8a2a1072b59ffff', 'customer_h3' => '8a2a1072b59ffff', 'payout_centimes' => 150000,
        ]);
        $failure = DeliveryFailure::create([
            'delivery_id' => $delivery->id, 'order_id' => $order->id, 'reason' => 'customer_unreachable',
            'food_instruction' => 'return', 'reported_at' => now(),
        ]);

        $list = $this->actingAs($this->admin)->getJson('/api/v1/admin/delivery-failures')->assertOk()
            ->assertJsonPath('data.0.order.customer_phone', '••••••••4567');
        $this->assertStringNotContainsString('891234567', (string) $list->getContent());
        $this->assertSame(0, AuditLog::where('action', 'customer.contact_viewed')->count());

        // Masked on the failure's own page too: support calling the
        // customer presses "Show number", which asks the order's
        // customer-phone route (PhoneRevealTest).
        $page = $this->actingAs($this->admin)->getJson("/api/v1/admin/delivery-failures/{$failure->public_id}")->assertOk()
            ->assertJsonPath('data.id', $failure->public_id)
            ->assertJsonPath('data.order.id', $order->public_id)
            ->assertJsonPath('data.order.customer_phone', '••••••••4567');
        $this->assertStringNotContainsString('891234567', (string) $page->getContent());
        $this->assertSame(0, AuditLog::where('action', 'customer.contact_viewed')->count());

        // Only for those who may see deliveries.
        $this->actingAs(User::factory()->owner()->create())->getJson("/api/v1/admin/delivery-failures/{$failure->public_id}")->assertForbidden();
    }

    #[Test]
    public function the_customer_page_has_everything_support_needs(): void
    {
        $customer = $this->customer(['name' => 'Didier Mbuyi', 'notify_offers' => true]);
        CustomerAddress::factory()->count(2)->create(['customer_id' => $customer->id]);
        $delivered = Order::factory()->create(['customer_id' => $customer->id, 'status' => OrderStatus::Delivered, 'delivered_at' => now()]);
        Order::factory()->create(['customer_id' => $customer->id, 'status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);
        Order::factory()->create();
        LoyaltyEntry::factory()->create(['customer_id' => $customer->id, 'reason' => 'earned', 'points' => 110, 'order_id' => $delivered->id]);

        DB::table('disputes')->insert([
            'public_id' => (string) Str::uuid(), 'order_id' => $delivered->id, 'opened_by_party' => 'customer',
            'reason_code' => 'missing_items', 'status' => 'open', 'currency' => 'CDF', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('support_cases')->insert([
            'public_id' => (string) Str::uuid(), 'reference' => 'SC-1001', 'source' => 'customer', 'topic_code' => 'late',
            'priority' => 'normal', 'status' => 'open', 'requester_id' => $customer->user_id,
            'city_id' => app(CityDirectory::class)->defaultId(), 'opened_at' => now(), 'respond_by' => now()->addHour(),
            'resolve_by' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->getJson("/api/v1/admin/customers/{$customer->public_id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Didier Mbuyi')
            ->assertJsonPath('data.account.id', $customer->user->public_id)
            ->assertJsonPath('data.account.suspended', false)
            ->assertJsonPath('data.saved_addresses', 2)
            ->assertJsonPath('data.notifications.offers', true)
            ->assertJsonPath('data.orders.total', 2)
            ->assertJsonPath('data.orders.delivered', 1)
            ->assertJsonPath('data.orders.cancelled', 1)
            ->assertJsonPath('data.orders.spent.0.total_centimes', 1100000)
            ->assertJsonPath('data.loyalty.balance', 110)
            ->assertJsonPath('data.disputes.0.reason_code', 'missing_items')
            ->assertJsonPath('data.support_cases.0.reference', 'SC-1001');

        // Their orders, through the orders list the page links from.
        $this->actingAs($this->admin)
            ->getJson("/api/v1/admin/orders?customer_id={$customer->public_id}")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    #[Test]
    public function only_administrators_who_may_see_orders_can_look_customers_up(): void
    {
        $customer = $this->customer();
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)->getJson('/api/v1/admin/customers')->assertForbidden();
        $this->actingAs($owner)->getJson("/api/v1/admin/customers/{$customer->public_id}")->assertForbidden();
        $this->actingAs($owner)->withHeader('Idempotency-Key', 'k1')
            ->postJson("/api/v1/admin/customers/{$customer->public_id}/goodwill", ['points' => 10, 'reason' => 'Late order'])
            ->assertForbidden();
        $this->assertSame(0, LoyaltyEntry::count());
    }

    #[Test]
    public function goodwill_points_are_given_once_with_a_reason_on_the_record(): void
    {
        $customer = $this->customer();

        $this->give($customer, 500, 'Order arrived an hour late', 'same-key')
            ->assertCreated()
            ->assertJsonPath('data.points', 500)
            ->assertJsonPath('data.balance', 500);

        // The same request again (a double click) gives nothing more.
        $this->give($customer, 500, 'Order arrived an hour late', 'same-key')->assertCreated();

        $this->assertSame(1, LoyaltyEntry::where('reason', 'goodwill')->count());
        $entry = LoyaltyEntry::firstOrFail();
        $this->assertSame($this->admin->id, (int) $entry->actor_id);

        $audit = AuditLog::where('action', 'customer.goodwill_points_given')->sole();
        $this->assertSame('Order arrived an hour late', $audit->reason);
        $this->assertSame(500, $audit->after['points']);
        $this->assertSame('late_order', $audit->after['reason_code']);
        $this->assertSame('late_order', $entry->goodwill_reason);

        // Staff see who gave it and why.
        $this->actingAs($this->admin)
            ->getJson("/api/v1/admin/customers/{$customer->public_id}/loyalty")
            ->assertOk()
            ->assertJsonPath('data.0.reason', 'goodwill')
            ->assertJsonPath('data.0.note', 'Order arrived an hour late')
            ->assertJsonPath('data.0.goodwill_reason', 'late_order')
            ->assertJsonPath('data.0.by', 'Grace Ops');

        // The customer sees the reason as a credit (plan S5), never
        // support's internal note.
        $this->forgetAuthenticatedUser();
        $this->actingAs($customer->user)
            ->withHeader('Accept-Language', 'en')
            ->getJson('/api/v1/customer/loyalty/ledger')
            ->assertOk()
            ->assertJsonPath('data.0.reason', 'goodwill')
            ->assertJsonPath('data.0.goodwill_reason', 'late_order')
            ->assertJsonPath('data.0.note', 'Late order credit')
            ->assertJsonMissing(['note' => 'Order arrived an hour late']);
    }

    #[Test]
    public function goodwill_needs_a_reason_from_the_list(): void
    {
        // Plan S5: a code the customer can be told, as well as support's words.
        $customer = $this->customer();

        $this->give($customer, 10, code: null)->assertStatus(422)->assertJsonValidationErrors('reason_code', 'error.details');
        $this->give($customer, 10, code: 'felt_like_it')->assertStatus(422)->assertJsonValidationErrors('reason_code', 'error.details');
        $this->assertSame(0, LoyaltyEntry::count());

        foreach (['missing_item', 'wrong_item', 'quality', 'other'] as $code) {
            $this->give($customer, 10, code: $code)->assertCreated()->assertJsonPath('data.reason_code', $code);
        }

        $this->assertSame(['missing_item', 'other', 'quality', 'wrong_item'], LoyaltyEntry::orderBy('goodwill_reason')->pluck('goodwill_reason')->all());
    }

    #[Test]
    public function the_customer_reads_each_reason_in_their_language_and_older_gifts_keep_their_wording(): void
    {
        $customer = $this->customer();
        // Given before the reason was recorded (plan S5): no code.
        LoyaltyEntry::factory()->create([
            'customer_id' => $customer->id, 'reason' => 'goodwill', 'points' => 50,
            'note' => 'Sorry about Tuesday', 'actor_id' => $this->admin->id, 'occurred_at' => now()->subDay(),
        ]);
        $this->give($customer, 20, code: 'missing_item');
        $this->forgetAuthenticatedUser();

        $this->actingAs($customer->user)->withHeader('Accept-Language', 'en')->getJson('/api/v1/customer/loyalty/ledger')
            ->assertOk()
            ->assertJsonPath('data.0.note', 'Missing item credit')
            ->assertJsonPath('data.1.goodwill_reason', null)
            ->assertJsonPath('data.1.note', 'A gift from TastyLife')
            ->assertJsonMissing(['note' => 'Sorry about Tuesday']);

        $this->actingAs($customer->user)->withHeader('Accept-Language', 'fr')->getJson('/api/v1/customer/loyalty/ledger')
            ->assertOk()
            ->assertJsonPath('data.0.note', 'Geste pour un article manquant')
            ->assertJsonPath('data.1.note', 'Un cadeau de TastyLife');
    }

    #[Test]
    public function only_a_goodwill_line_can_carry_a_goodwill_reason(): void
    {
        $customer = $this->customer();

        $this->expectException(QueryException::class);
        LoyaltyEntry::factory()->create(['customer_id' => $customer->id, 'reason' => 'bonus', 'goodwill_reason' => 'late_order']);
    }

    #[Test]
    public function a_note_the_system_wrote_is_given_as_a_code_not_as_raw_text(): void
    {
        // PR #60 review: the page showed "item_taken_off".
        $customer = $this->customer();
        $order = Order::factory()->create(['customer_id' => $customer->id]);
        LoyaltyEntry::factory()->create([
            'customer_id' => $customer->id,
            'reason' => 'reversed',
            'points' => 40,
            'order_id' => $order->id,
            'note' => LoyaltyLedger::PARTIAL_RETURN_NOTE,
            'occurred_at' => now()->subMinute(),
        ]);
        LoyaltyEntry::factory()->create(['customer_id' => $customer->id, 'reason' => 'adjustment', 'points' => 5, 'note' => 'Typed by support']);

        $this->actingAs($this->admin)->getJson("/api/v1/admin/customers/{$customer->public_id}/loyalty")
            ->assertOk()
            ->assertJsonPath('data.0.note', 'Typed by support')
            ->assertJsonPath('data.0.note_code', null)
            ->assertJsonPath('data.1.note', null)
            ->assertJsonPath('data.1.note_code', 'item_taken_off');
    }

    #[Test]
    public function goodwill_needs_a_retry_key_and_a_reason(): void
    {
        $customer = $this->customer();

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/customers/{$customer->public_id}/goodwill", ['points' => 10, 'reason' => 'Late order'])
            ->assertStatus(422);

        $this->give($customer, 10, '')->assertStatus(422);
        $this->give($customer, 0)->assertStatus(422);
        $this->assertSame(0, LoyaltyEntry::count());
    }

    #[Test]
    public function goodwill_is_capped_per_gift_and_per_thirty_days(): void
    {
        config(['growth.goodwill.max_points_per_grant' => 1000, 'growth.goodwill.max_points_per_30_days' => 1500]);
        $customer = $this->customer();

        $this->give($customer, 1001)->assertStatus(422)->assertJsonPath('error.details.points.0', 'Give between 1 and 1000 points at a time.');
        $this->give($customer, 1000)->assertCreated();
        $this->give($customer, 600)->assertStatus(422);
        $this->give($customer, 500)->assertCreated();

        // A month later the allowance is back.
        $this->travel(31)->days();
        $this->give($customer, 1000)->assertCreated();

        $this->assertSame(2500, (int) LoyaltyEntry::where('customer_id', $customer->id)->sum('points'));
    }

    #[Test]
    public function one_administrator_can_give_only_so_many_points_a_day_to_everyone_together(): void
    {
        // PR #60 review, NF-167.
        config([
            'growth.goodwill.max_points_per_grant' => 1000,
            'growth.goodwill.max_points_per_30_days' => 100000,
            'growth.goodwill.max_points_per_admin_per_day' => 1500,
        ]);
        [$a, $b, $c] = [$this->customer(), $this->customer(), $this->customer()];

        $this->give($a, 1000)->assertCreated();
        $this->give($b, 500)->assertCreated();
        $this->give($c, 1)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonPath('error.details.limit', 'per_administrator')
            ->assertJsonPath('error.details.points.0', 'You can give 0 more goodwill points in the next 24 hours (at most 1500 a day for one administrator). Ask another administrator if more is needed.');

        // The refusal is on the trail; the points are not in the ledger.
        $refused = AuditLog::where('action', 'customer.goodwill_refused')->sole();
        $this->assertSame($this->admin->id, (int) $refused->actor_id);
        $this->assertSame('per_administrator', $refused->after['limit']);
        $this->assertSame(1500, $refused->after['given_last_24_hours']);
        $this->assertSame(0, LoyaltyEntry::where('customer_id', $c->id)->count());

        // Another administrator has their own allowance.
        $other = User::factory()->admin()->create();
        $this->forgetAuthenticatedUser();
        $this->actingAs($other)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/customers/{$c->public_id}/goodwill", ['points' => 300, 'reason' => 'Order arrived an hour late', 'reason_code' => 'late_order'])
            ->assertCreated();

        // A day later the first one's is back.
        $this->forgetAuthenticatedUser();
        $this->travel(25)->hours();
        $this->give($c, 1000)->assertCreated();
    }

    #[Test]
    public function an_erased_account_gets_no_points(): void
    {
        $customer = Customer::factory()->create(['user_id' => null]);

        $this->give($customer, 10)->assertStatus(409)->assertJsonPath('error.code', 'ACCOUNT_DELETED');
    }

    #[Test]
    public function a_deleted_account_is_shown_as_deleted_and_support_cannot_act_on_it(): void
    {
        // PR #60 review, NF-166: deleting used to look like a suspension,
        // which support could undo or reward.
        $customer = $this->customer(['name' => 'Didier Mbuyi']);
        $suspended = $this->customer(['name' => 'Stopped']);
        $suspended->user->suspend('Fraud', $this->admin);
        $login = $customer->user;
        app(AccountDeletion::class)->delete($customer, $login);

        $this->assertTrue($login->fresh()->isDeleted());
        $this->actingAs($this->admin)->getJson("/api/v1/admin/customers/{$customer->public_id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'deleted')
            ->assertJsonPath('data.account.deleted', true);

        // Listed apart from the accounts support suspended.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?status=deleted&q=deleted')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $customer->public_id);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?status=suspended')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $suspended->public_id);

        // No points, no reinstating, no other account action.
        $this->give($customer, 10)->assertStatus(409)->assertJsonPath('error.code', 'ACCOUNT_DELETED');
        foreach (['reinstate', 'suspend', 'sign-out-everywhere', 'two-factor/reset'] as $action) {
            $this->actingAs($this->admin)
                ->postJson("/api/v1/admin/accounts/{$login->public_id}/{$action}", ['reason' => 'Customer called back'])
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'ACCOUNT_DELETED');
        }

        $fresh = $login->fresh();
        $this->assertTrue($fresh->isSuspended());
        $this->assertSame('Account deleted by the customer', $fresh->suspended_reason);
        $this->assertSame(0, LoyaltyEntry::where('customer_id', $customer->id)->count());
        $this->assertSame(0, AuditLog::where('action', 'account.reinstated')->count());
        $this->assertSame(1, AuditLog::where('action', 'customer.account_deleted')->count());

        // The account search says so too.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/accounts?search=deleted-')
            ->assertOk()->assertJsonPath('data.0.deleted', true);
    }

    #[Test]
    public function accounts_deleted_before_the_mark_existed_are_found_and_marked(): void
    {
        $customer = $this->customer();
        $login = $customer->user;
        app(AccountDeletion::class)->delete($customer, $login);
        // As it was before 2026_12_09_210100: only suspended.
        DB::table('users')->where('id', $login->id)->update(['account_deleted_at' => null]);
        $stopped = $this->customer()->user;
        $stopped->suspend('Fraud', $this->admin);

        (require database_path('migrations/2026_12_09_210100_mark_deleted_accounts.php'))->up();

        $this->assertTrue($login->fresh()->isDeleted());
        $this->assertFalse($stopped->fresh()->isDeleted());
    }

    #[Test]
    public function a_phone_number_is_looked_up_exactly_through_an_index_and_names_through_trigrams(): void
    {
        // Review M3.
        $didier = $this->customer(['name' => 'Didier Mbuyi', 'phone' => '+243891234567']);
        $this->customer(['name' => 'Other', 'phone' => '+243899891234']);

        // Part of a number is not a search for "contains": it is a number, looked up exactly.
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?q=891234')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin)->getJson('/api/v1/admin/customers?q='.urlencode('+243 89 123 4567'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $didier->public_id)
            // No second scan for a total.
            ->assertJsonPath('meta.total', null);

        DB::statement('set local enable_seqscan = off');
        $plan = fn (string $q): string => collect(DB::select('explain '.app(CustomerDirectory::class)->query(['q' => $q])->toRawSql()))
            ->map(fn ($row): string => (string) ((array) $row)['QUERY PLAN'])->implode("\n");

        // Through the keyed fingerprint: the number itself is encrypted (G-71).
        $this->assertStringContainsString('customers_phone_hash_unique', $plan('0891234567'));
        $this->assertTrue(CustomerDirectory::containsSearch(), 'pg_trgm is enabled by the migration.');
        $this->assertMatchesRegularExpression('/customers_(name|email)_trgm_index/', $plan('mbuyi'));
    }

    #[Test]
    public function without_trigrams_names_match_from_the_start(): void
    {
        $this->customer(['name' => 'Didier Mbuyi']);
        $cache = new \ReflectionProperty(CustomerDirectory::class, 'contains');
        $saved = $cache->getValue();
        $cache->setValue(null, [(string) config('database.default') => false]);

        try {
            $this->assertSame(1, app(CustomerDirectory::class)->query(['q' => 'didi'])->count());
            $this->assertSame(0, app(CustomerDirectory::class)->query(['q' => 'mbuyi'])->count());
        } finally {
            $cache->setValue(null, $saved);
        }
    }

    #[Test]
    public function disputes_and_support_cases_are_shown_only_to_those_who_may_open_them(): void
    {
        // Review L1.
        $customer = $this->customer();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('admin.order.view');

        $this->actingAs($viewer)->getJson("/api/v1/admin/customers/{$customer->public_id}")
            ->assertOk()->assertJsonPath('data.disputes', null)->assertJsonPath('data.support_cases', null);

        $viewer->givePermissionTo('admin.dispute.manage');
        $this->forgetAuthenticatedUser();
        $this->actingAs($viewer->fresh())->getJson("/api/v1/admin/customers/{$customer->public_id}")
            ->assertOk()->assertJsonPath('data.disputes', [])->assertJsonPath('data.support_cases', null);
    }
}
