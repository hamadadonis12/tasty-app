<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\CartValidator;
use App\Application\Customers\LoyaltyLedger;
use App\Application\Customers\OrderPlacement;
use App\Application\Growth\LoyaltyTiers;
use App\Application\Growth\Referrals;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DiscountCode;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\Referral;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Referrals, loyalty tiers and discount codes with their abuse limits
 * (audit G-127).
 */
final class GrowthTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function newCustomer(string $phone): Customer
    {
        $customer = Customer::factory()->create(['phone' => $phone]);
        CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $customer->id]);

        return $customer;
    }

    private function code(array $overrides = []): DiscountCode
    {
        return DiscountCode::create($overrides + [
            'code' => 'WELCOME10', 'kind' => 'percent', 'percent_bps' => 1000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
        ]);
    }

    private function place(Customer $customer, string $key, ?string $code = null): Order
    {
        $line = [['item_id' => $this->dish->public_id, 'quantity' => 2]];
        $quote = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), $line, ...self::HOME);

        return app(OrderPlacement::class)->place($customer, $this->branch, CustomerAddress::where('customer_id', $customer->id)->firstOrFail(),
            $line, $key, clientTotalCentimes: $quote['total_centimes'], discountCode: $code);
    }

    // --- Referrals ------------------------------------------------------------

    #[Test]
    public function the_referrer_is_rewarded_after_the_referees_first_delivered_order(): void
    {
        $friend = $this->newCustomer('+243850000002');
        $code = app(Referrals::class)->codeFor($this->customer);
        $this->assertSame($code, app(Referrals::class)->codeFor($this->customer), 'One code per customer.');

        $this->actingAs($this->customerUser($friend))->postJson('/api/v1/customer/referral', ['code' => strtolower($code)])->assertCreated();

        // Signing up earns nothing.
        $this->assertSame(0, app(LoyaltyLedger::class)->balanceFor($this->customer));

        $order = $this->deliveredOrder(customer: $friend);
        app(Referrals::class)->orderDelivered($order);
        app(Referrals::class)->orderDelivered($order);

        $this->assertSame(200, (int) LoyaltyEntry::where('customer_id', $this->customer->id)->where('reason', 'referral')->sum('points'));
        $this->assertSame('rewarded', Referral::firstOrFail()->status);

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/referral')
            ->assertOk()->assertJsonPath('data.code', $code)->assertJsonPath('data.rewarded', 1);
    }

    #[Test]
    public function referral_codes_have_limits(): void
    {
        $code = app(Referrals::class)->codeFor($this->customer);
        $me = $this->customerUser();

        // Not your own.
        $this->actingAs($me)->postJson('/api/v1/customer/referral', ['code' => $code])
            ->assertStatus(422)->assertJsonPath('error.details.reason', 'own_code');

        // Not after a first order.
        $ordered = $this->newCustomer('+243850000003');
        $this->deliveredOrder(customer: $ordered);
        $this->actingAs($this->customerUser($ordered))->postJson('/api/v1/customer/referral', ['code' => $code])
            ->assertStatus(422)->assertJsonPath('error.details.reason', 'already_ordered');

        // Not long after signing up.
        $old = $this->newCustomer('+243850000004');
        $old->forceFill(['created_at' => now()->subDays(45)])->save();
        $this->actingAs($this->customerUser($old))->postJson('/api/v1/customer/referral', ['code' => $code])
            ->assertStatus(422)->assertJsonPath('error.details.reason', 'too_late');

        // Once only.
        $new = $this->newCustomer('+243850000005');
        $other = app(Referrals::class)->codeFor($ordered);
        $this->actingAs($this->customerUser($new))->postJson('/api/v1/customer/referral', ['code' => $code])->assertCreated();
        $this->actingAs($this->customerUser($new))->postJson('/api/v1/customer/referral', ['code' => $other])
            ->assertStatus(422)->assertJsonPath('error.details.reason', 'already_referred');
    }

    #[Test]
    public function a_referrer_is_rewarded_at_most_so_often_and_only_for_a_real_order(): void
    {
        config(['growth.referrals.max_rewards_per_month' => 1]);
        $referrals = app(Referrals::class);
        $code = $referrals->codeFor($this->customer);

        $a = $this->newCustomer('+243850000006');
        $b = $this->newCustomer('+243850000007');
        $c = $this->newCustomer('+243850000008');
        foreach ([$a, $b, $c] as $friend) {
            $referrals->apply($friend, $code);
        }

        $referrals->orderDelivered($this->deliveredOrder(customer: $a));
        $referrals->orderDelivered($this->deliveredOrder(['total_centimes' => 100000, 'subtotal_centimes' => 50000], customer: $b));
        $referrals->orderDelivered($this->deliveredOrder(customer: $c));

        $this->assertSame(['rewarded', 'void', 'void'], Referral::orderBy('id')->pluck('status')->all());
        $this->assertSame(['order_below_minimum', 'referrer_monthly_limit'], Referral::where('status', 'void')->orderBy('id')->pluck('void_code')->all());
        $this->assertSame(200, app(LoyaltyLedger::class)->balanceFor($this->customer));
    }

    #[Test]
    public function review_f10_fees_and_tax_do_not_make_a_small_order_qualify(): void
    {
        $referrals = app(Referrals::class);
        $friend = $this->newCustomer('+243850000009');
        $referrals->apply($friend, $referrals->codeFor($this->customer));

        // 8,000 FC of food (below the 10,000 FC minimum) and 3,000 FC of fees.
        $referrals->orderDelivered($this->deliveredOrder(['subtotal_centimes' => 800000, 'delivery_fee_centimes' => 300000, 'total_centimes' => 1100000], customer: $friend));

        $this->assertSame('order_below_minimum', Referral::sole()->getAttribute('void_code'));
    }

    #[Test]
    public function review_f10_the_food_after_discounts_counts_toward_the_minimum(): void
    {
        $referrals = app(Referrals::class);
        $friend = $this->newCustomer('+243850000010');
        $referrals->apply($friend, $referrals->codeFor($this->customer));

        // 12,000 FC of food, 3,000 FC of it paid with a discount: 9,000 FC.
        $referrals->orderDelivered($this->deliveredOrder(['subtotal_centimes' => 1200000, 'discount_centimes' => 300000, 'total_centimes' => 1100000], customer: $friend));

        $this->assertSame('order_below_minimum', Referral::sole()->getAttribute('void_code'));
    }

    #[Test]
    public function review_f10_the_monthly_cap_is_counted_under_the_referrers_lock(): void
    {
        $referrals = app(Referrals::class);
        $friend = $this->newCustomer('+243850000011');
        $referrals->apply($friend, $referrals->codeFor($this->customer));
        $order = $this->deliveredOrder(customer: $friend);

        $seen = [];
        DB::listen(function (QueryExecuted $q) use (&$seen): void {
            $sql = strtolower($q->sql);
            if (preg_match('/^select .* from "customers" .*for update/s', $sql) && in_array($this->customer->id, $q->bindings, true)) {
                $seen[] = 'referrer_locked';
            } elseif (str_contains($sql, 'count(*)') && str_contains($sql, '"referrals"')) {
                $seen[] = 'cap_counted';
            }
        });

        DB::transaction(fn () => $referrals->orderDelivered($order));

        $this->assertSame(['referrer_locked', 'cap_counted'], $seen);
        $this->assertSame('rewarded', Referral::sole()->getAttribute('status'));
    }

    // --- Tiers ----------------------------------------------------------------

    #[Test]
    public function a_higher_tier_earns_more_points_per_order(): void
    {
        $tiers = app(LoyaltyTiers::class);
        $this->assertSame('bronze', $tiers->tierFor($this->customer)['code']);
        $this->assertSame(500, $tiers->nextTierFor($this->customer)['points_needed']);

        LoyaltyEntry::factory()->create(['customer_id' => $this->customer->id, 'reason' => 'earned', 'points' => 600, 'occurred_at' => now()->subMonth()]);
        $this->assertSame('silver', $tiers->tierFor($this->customer)['code']);

        // 10,000 FC of food (the 2,000 FC delivery fee earns nothing, G-174):
        // 1 point per 100 FC = 100, silver x1.25 = 125.
        $order = $this->deliveredOrder();
        $entry = app(LoyaltyLedger::class)->earnForDelivered($order);
        $this->assertSame(125, $entry?->points);

        // Spending does not lower the tier; a year-old earning stops counting.
        LoyaltyEntry::where('points', 600)->update(['occurred_at' => now()->subMonths(13)]);
        $this->assertSame('bronze', $tiers->tierFor($this->customer)['code']);

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty', ['Accept-Language' => 'fr'])
            ->assertOk()->assertJsonPath('data.tier.name', 'Bronze')->assertJsonPath('data.next_tier.code', 'silver');
    }

    #[Test]
    public function system_ledger_entries_store_no_sentence_and_are_worded_when_read(): void
    {
        $order = $this->deliveredOrder();
        app(LoyaltyLedger::class)->earnForDelivered($order);
        $this->assertNull(LoyaltyEntry::firstOrFail()->note);

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty/ledger', ['Accept-Language' => 'fr'])
            ->assertOk()->assertJsonPath('data.0.note', 'Commande livrée '.$order->reference);
    }

    // --- Discount codes -------------------------------------------------------

    #[Test]
    public function a_discount_code_comes_off_the_food_and_is_recorded(): void
    {
        $this->code(['max_discount_minor' => 100000]);

        $order = $this->place($this->customer, 'd-1', ' welcome10 ');

        // 10% of 17,000 FC capped at 1,000 FC.
        $this->assertSame(100000, $order->code_discount_centimes);
        $this->assertSame(100000, $order->discount_centimes);
        $this->assertSame($order->subtotal_centimes + $order->delivery_fee_centimes - 100000, $order->total_centimes);
        $this->assertSame(1, DiscountCode::firstOrFail()->uses_count);
    }

    #[Test]
    public function a_code_is_refused_past_its_limits(): void
    {
        $code = $this->code(['max_uses_total' => 2, 'min_subtotal_minor' => 100000]);

        $this->place($this->customer, 'd-1', 'WELCOME10');
        $this->deliverAndClear($this->customer);

        // Once per customer.
        $this->assertRefused(fn () => $this->place($this->customer, 'd-2', 'WELCOME10'), 'already_used');

        $friend = $this->newCustomer('+243850000010');
        $this->place($friend, 'd-3', 'WELCOME10');
        $this->deliverAndClear($friend);

        // Used up.
        $third = $this->newCustomer('+243850000011');
        $this->assertRefused(fn () => $this->place($third, 'd-4', 'WELCOME10'), 'exhausted');

        // Expired, first order only, another restaurant.
        $code->forceFill(['max_uses_total' => null, 'ends_at' => now()->subMinute()])->save();
        $this->assertRefused(fn () => $this->place($third, 'd-5', 'WELCOME10'), 'expired');
        $this->code(['code' => 'FIRST', 'first_order_only' => true]);
        $this->assertRefused(fn () => $this->place($friend, 'd-6', 'FIRST'), 'first_order_only');
        $this->code(['code' => 'ELSEWHERE', 'restaurant_id' => Restaurant::factory()->create()->id]);
        $this->assertRefused(fn () => $this->place($third, 'd-7', 'ELSEWHERE'), 'wrong_restaurant');
        $this->assertRefused(fn () => $this->place($third, 'd-8', 'NOPE'), 'unknown');
    }

    #[Test]
    public function a_cancelled_order_gives_the_code_back(): void
    {
        $this->code();
        $order = $this->place($this->customer, 'd-1', 'WELCOME10');

        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'test', CancellationReason::CustomerCancelled);

        $this->assertSame(0, DiscountCode::firstOrFail()->uses_count);
        $this->place($this->customer, 'd-2', 'WELCOME10');
        $this->assertSame(1, DiscountCode::firstOrFail()->uses_count);
    }

    #[Test]
    public function the_cart_quote_previews_a_code_without_failing(): void
    {
        $this->code();
        $body = [
            'branch_id' => $this->branch->public_id, 'lat' => self::HOME[0], 'lng' => self::HOME[1],
            'lines' => [['item_id' => $this->dish->public_id, 'quantity' => 1]],
        ];

        $this->postJson('/api/v1/customer/cart/validate', $body + ['discount_code' => 'WELCOME10'])
            ->assertOk()->assertJsonPath('data.discount.valid', false)->assertJsonPath('data.discount.reason', 'sign_in_required');

        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', $body + ['discount_code' => 'WELCOME10'])
            ->assertOk()->assertJsonPath('data.discount.valid', true)->assertJsonPath('data.discount.amount_minor', 85000);

        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', $body + ['discount_code' => 'BOGUS'])
            ->assertOk()->assertJsonPath('data.discount.valid', false)->assertJsonPath('data.discount.reason', 'unknown');
    }

    #[Test]
    public function admins_create_codes_and_cannot_reuse_one(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/discount-codes', [
            'code' => 'rentree', 'kind' => 'fixed', 'amount_minor' => 200000, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1, 'max_uses_total' => 100,
        ], ['Idempotency-Key' => 'c-1'])->assertCreated()->assertJsonPath('data.code', 'RENTREE');

        $this->actingAs($this->admin)->postJson('/api/v1/admin/discount-codes', [
            'code' => 'RENTREE', 'kind' => 'fixed', 'amount_minor' => 1, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1,
        ], ['Idempotency-Key' => 'c-2'])->assertStatus(422);

        $this->actingAs($this->owner)->getJson('/api/v1/admin/discount-codes')->assertForbidden();
    }

    private function deliverAndClear(Customer $customer): void
    {
        Order::where('customer_id', $customer->id)->update(['status' => 'delivered', 'delivered_at' => now()]);
    }

    private function assertRefused(callable $call, string $reason): void
    {
        try {
            $call();
            $this->fail("Expected the code to be refused ({$reason}).");
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::DiscountCodeInvalid, $e->errorCode);
            $this->assertSame($reason, $e->details['reason']);
        }
    }
}
