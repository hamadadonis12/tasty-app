<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\CartValidator;
use App\Application\Customers\OrderPlacement;
use App\Application\Orders\OrderStateMachine;
use App\Application\Settlements\SettlementGenerator;
use App\Application\Settlements\VoucherFunding;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AuditLog;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\Order;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Vouchers: batches of single-use codes, budgets, eligibility and who pays
 * (close-out: vouchers and promotions).
 */
final class VouchersTest extends TestCase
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

    private function place(Customer $customer, string $key, ?string $code = null): Order
    {
        $line = [['item_id' => $this->dish->public_id, 'quantity' => 2]];
        $quote = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), $line, ...self::HOME);

        return app(OrderPlacement::class)->place($customer, $this->branch, CustomerAddress::where('customer_id', $customer->id)->firstOrFail(),
            $line, $key, clientTotalCentimes: $quote['total_centimes'], discountCode: $code);
    }

    /** @param array<string, mixed> $overrides */
    private function code(array $overrides = []): DiscountCode
    {
        return DiscountCode::create($overrides + [
            'code' => 'SAVE', 'kind' => 'fixed', 'amount_minor' => 100000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
        ]);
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

    #[Test]
    public function a_batch_makes_single_use_codes_that_can_be_downloaded_and_closed(): void
    {
        $id = $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/vouchers/batches', [
                'name' => 'Flyers Gombe', 'prefix' => 'gb', 'quantity' => 50,
                'kind' => 'percent', 'percent_bps' => 2000, 'currency' => 'CDF',
                'starts_at' => now()->toIso8601String(), 'max_discount_minor' => 300000,
            ])
            ->assertCreated()
            ->assertJsonPath('data.quantity', 50)
            ->assertJsonPath('data.active_codes', 50)
            ->assertJsonPath('data.rules.max_uses_total', 1)
            ->json('data.id');

        $codes = DiscountCode::query()->whereNotNull('voucher_batch_id')->pluck('code');
        $this->assertCount(50, $codes);
        $this->assertCount(50, $codes->unique());
        $this->assertTrue($codes->every(fn (string $c): bool => str_starts_with($c, 'GB') && strlen($c) === 10));

        // One use only: a second customer cannot reuse a code.
        $first = (string) $codes->first();
        $this->place($this->customer, 'b-1', $first);
        $this->assertRefused(fn () => $this->place($this->newCustomer('+243850000020'), 'b-2', $first), 'exhausted');

        $csv = $this->actingAs($this->admin)->get("/api/v1/admin/vouchers/batches/{$id}/codes")->assertOk()->streamedContent();
        $this->assertSame(51, count(array_filter(explode("\n", $csv))));
        $this->assertStringContainsString($first.',yes,yes', $csv);
        $this->assertTrue(AuditLog::where('action', 'voucher_batch.downloaded')->exists());

        $this->actingAs($this->admin)->postJson("/api/v1/admin/vouchers/batches/{$id}/close", ['reason' => 'Campaign over'])
            ->assertOk()->assertJsonPath('data.codes_switched_off', 50)->assertJsonPath('data.performance.uses', 1);
    }

    #[Test]
    public function a_budget_gives_what_is_left_then_refuses_and_a_cancellation_puts_it_back(): void
    {
        $this->code(['budget_minor' => 150000]);

        $this->assertSame(100000, $this->place($this->customer, 'g-1', 'SAVE')->code_discount_centimes);
        $second = $this->place($this->newCustomer('+243850000021'), 'g-2', 'SAVE');
        // Only 50,000 left in the budget.
        $this->assertSame(50000, $second->code_discount_centimes);
        $this->assertRefused(fn () => $this->place($this->newCustomer('+243850000022'), 'g-3', 'SAVE'), 'budget_spent');

        app(OrderStateMachine::class)->transition($second, OrderStatus::Cancelled, null, 'test', CancellationReason::CustomerCancelled);
        $this->assertSame(100000, DiscountCode::firstOrFail()->spent_minor);
    }

    #[Test]
    public function eligibility_limits_who_may_use_a_code(): void
    {
        $this->code(['code' => 'NEWBIE', 'max_previous_orders' => 0, 'max_uses_per_customer' => 5]);
        $this->code(['code' => 'COMEBACK', 'lapsed_days' => 30, 'max_uses_per_customer' => 5]);

        $this->place($this->customer, 'e-1', 'NEWBIE');
        $this->assertRefused(fn () => $this->place($this->customer, 'e-2', 'NEWBIE'), 'too_many_orders');
        $this->assertRefused(fn () => $this->place($this->customer, 'e-3', 'COMEBACK'), 'ordered_recently');

        Carbon::setTestNow(now()->addDays(31));
        $this->assertSame(100000, $this->place($this->customer, 'e-4', 'COMEBACK')->code_discount_centimes);
    }

    #[Test]
    public function a_shared_voucher_charges_the_restaurant_its_part_on_the_statement_once(): void
    {
        $this->code(['funded_by' => 'shared', 'restaurant_share_bps' => 4000, 'restaurant_id' => $this->restaurant->id]);

        $order = $this->place($this->customer, 'f-1', 'SAVE');
        $this->assertSame(40000, DiscountRedemption::where('order_id', $order->id)->value('restaurant_share_minor'));

        $order->forceFill(['status' => OrderStatus::Delivered->value, 'delivered_at' => now()])->save();
        $city = City::query()->findOrFail($this->restaurant->city_id);
        Carbon::setTestNow(now()->addWeek());
        [$start, $end] = SettlementGenerator::lastWeek($city);

        app(SettlementGenerator::class)->generate($city, $start, $end);
        app(VoucherFunding::class)->chargeDue($city, $end);

        $charges = SettlementAdjustment::where('reason_code', VoucherFunding::REASON)->get();
        $this->assertCount(1, $charges);
        $this->assertSame(-40000, (int) $charges->first()?->amount_minor);
        // It went onto the statement made in the same run.
        $this->assertNotNull($charges->first()?->settlement_statement_id);
    }

    #[Test]
    public function only_a_restaurant_code_can_be_paid_by_a_restaurant_and_codes_need_the_permission(): void
    {
        $body = [
            'code' => 'RESTO', 'kind' => 'fixed', 'amount_minor' => 1000, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1, 'funded_by' => 'restaurant',
        ];

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/vouchers', $body)->assertStatus(422);

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/vouchers', $body + ['restaurant_id' => $this->restaurant->public_id, 'budget_minor' => 500000])
            ->assertCreated()->assertJsonPath('data.funded_by', 'restaurant')->assertJsonPath('data.budget_left_minor', 500000);

        $this->actingAs($this->owner)->getJson('/api/v1/admin/vouchers')->assertForbidden();
    }

    #[Test]
    public function a_code_cannot_be_tied_to_a_restaurant_that_is_not_live(): void
    {
        // Staging report R14: the voucher form offered restaurants not live yet.
        $this->restaurant->forceFill(['status' => RestaurantStatus::Pending])->save();

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/vouchers', [
                'code' => 'NOTLIVE', 'kind' => 'fixed', 'amount_minor' => 1000, 'currency' => 'CDF',
                'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1, 'funded_by' => 'platform',
                'restaurant_id' => $this->restaurant->public_id,
            ])
            ->assertStatus(422)->assertJsonPath('error.details.restaurant_id.0', fn (?string $m): bool => str_contains((string) $m, 'not live'));
    }

    #[Test]
    public function every_code_is_made_on_vouchers_including_one_for_a_single_customer_or_shown_to_all(): void
    {
        // Staging report S21: Growth and Vouchers both made codes; Vouchers
        // is the one place now, so it does what Growth's form did.
        $customer = Customer::factory()->create();
        $base = [
            'kind' => 'fixed', 'amount_minor' => 1000, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1,
        ];

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/vouchers', $base + ['code' => 'SORRY1', 'customer_id' => $customer->public_id])
            ->assertCreated()->assertJsonPath('data.customer.id', $customer->public_id)->assertJsonPath('data.advertised', false);

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/vouchers', $base + ['code' => 'NOEL26', 'advertised' => true])
            ->assertCreated()->assertJsonPath('data.advertised', true)->assertJsonPath('data.customer', null);

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/vouchers', $base + ['code' => 'BOTH26', 'advertised' => true, 'customer_id' => $customer->public_id])
            ->assertStatus(422);
    }
}
