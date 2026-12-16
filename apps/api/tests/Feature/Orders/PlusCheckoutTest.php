<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Customers\CartValidator;
use App\Application\Customers\LoyaltyLedger;
use App\Application\Customers\OrderPlacement;
use App\Application\Growth\LoyaltyProgramme;
use App\Application\Growth\PlusBenefits;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryFeeRule;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\PlusPlan;
use App\Models\PlusSubscription;
use App\Models\RewardVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * TastyLife Plus at checkout (docs/ops/tastylife-plus.md): free delivery
 * for members shown with its saving and charged the same at placement,
 * paid by TastyLife (the restaurant's figures unchanged), its minimum and
 * monthly limit, a cancelled order giving its use back, what a non-member
 * would save, extra points on delivery, and a voucher bought with points.
 */
final class PlusCheckoutTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private PlusPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        // A flat 2,000 FC delivery fee.
        DeliveryFeeRule::create(['name' => 'Flat', 'base_fee_centimes' => 200000, 'per_ring_centimes' => 0]);
        $this->plan = PlusPlan::query()->create([
            'code' => 'monthly', 'name_en' => 'Plus', 'name_fr' => 'Plus', 'price_minor' => 1500000, 'currency' => 'CDF', 'period_days' => 30,
            'benefits' => ['free_delivery' => ['enabled' => true, 'min_order_minor' => 1000000, 'max_per_month' => 1], 'points_multiplier_percent' => 200],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(?Customer $customer = null): PlusSubscription
    {
        return PlusSubscription::query()->create([
            'customer_id' => ($customer ?? $this->customer)->id, 'plus_plan_id' => $this->plan->id, 'status' => 'active', 'source' => 'gift',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(20), 'currency' => 'CDF',
        ]);
    }

    /** @return array<string, mixed> */
    private function quote(int $quantity = 2): array
    {
        return $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'lat' => self::HOME[0],
            'lng' => self::HOME[1],
            'lines' => [['item_id' => $this->dish->public_id, 'quantity' => $quantity]],
        ])->assertOk()->json('data');
    }

    private function place(string $key, int $quantity = 2, ?int $payable = null): Order
    {
        $lines = [['item_id' => $this->dish->public_id, 'quantity' => $quantity]];
        $cart = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), $lines, ...self::HOME);

        return app(OrderPlacement::class)->place($this->customer, $this->branch, CustomerAddress::where('customer_id', $this->customer->id)->firstOrFail(),
            $lines, $key, clientTotalCentimes: $cart['total_centimes'], clientPayableCentimes: $payable);
    }

    #[Test]
    public function a_member_sees_free_delivery_at_checkout_and_is_charged_the_same(): void
    {
        $this->member();

        $quote = $this->quote();
        $this->assertTrue($quote['plus']['applied']);
        $this->assertSame(200000, $quote['plus']['saving_centimes']);
        $this->assertSame(200000, $quote['plus']['parts']['delivery_centimes']);
        $this->assertSame(1700000 + 200000, $quote['total_centimes']);
        $this->assertSame(1700000, $quote['payable_total_centimes']);

        $order = $this->place('plus-1', payable: $quote['payable_total_centimes']);

        // The fee stays on the order for the driver; TastyLife pays it.
        $this->assertSame(200000, (int) $order->delivery_fee_centimes);
        $this->assertSame(200000, (int) $order->getAttribute('plus_discount_centimes'));
        $this->assertSame(200000, (int) $order->discount_centimes);
        $this->assertSame(1700000, (int) $order->total_centimes);
        $this->assertSame(0, (int) $order->getAttribute('offer_discount_centimes'));
        $this->assertSame(1, app(PlusBenefits::class)->usedThisMonth((int) $this->customer->id));
    }

    #[Test]
    public function the_minimum_and_the_monthly_limit_hold_and_a_cancelled_order_gives_its_use_back(): void
    {
        $this->member();

        $small = $this->quote(1);
        $this->assertFalse($small['plus']['applied']);
        $this->assertSame('below_minimum', $small['plus']['reason']);
        $this->assertSame(850000 + 200000, $small['payable_total_centimes']);

        $first = $this->place('plus-2');
        $this->assertSame(200000, (int) $first->getAttribute('plus_discount_centimes'));

        $again = $this->quote();
        $this->assertSame('monthly_limit', $again['plus']['reason']);
        $this->assertSame(0, $again['plus']['free_deliveries_left']);

        app(OrderStateMachine::class)->transition($first->fresh(), OrderStatus::Cancelled, null, 'test', CancellationReason::CustomerCancelled);

        $this->assertTrue($this->quote()['plus']['applied']);
    }

    #[Test]
    public function a_non_member_is_told_what_plus_would_save(): void
    {
        $quote = $this->quote();

        $this->assertFalse($quote['plus']['member']);
        $this->assertFalse($quote['plus']['applied']);
        $this->assertSame(200000, $quote['plus']['would_save_centimes']);
        $this->assertSame(1700000 + 200000, $quote['payable_total_centimes']);
    }

    #[Test]
    public function a_member_earns_the_plans_extra_points_on_delivery(): void
    {
        $this->member();
        $order = $this->deliveredOrder(['placed_at' => now()->subHour()]);

        $entry = app(LoyaltyLedger::class)->earnForDelivered($order);

        // 10 000 FC of food: 100 points, doubled by the plan.
        $this->assertSame(200, $entry?->points);
    }

    #[Test]
    public function a_voucher_bought_with_points_takes_off_the_delivery_fee_and_comes_back_on_cancel(): void
    {
        app(LoyaltyProgramme::class)->save(['redeem' => ['free_delivery_voucher' => ['enabled' => true, 'points' => 500]]], User::factory()->admin()->create());
        LoyaltyEntry::create(['customer_id' => $this->customer->id, 'reason' => 'bonus', 'points' => 800, 'occurred_at' => now()]);

        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/loyalty/vouchers', ['option' => 'free_delivery_voucher'], ['Idempotency-Key' => 'v-1'])
            ->assertCreated()->assertJsonPath('data.points_spent', 500);
        $this->assertSame(300, app(LoyaltyLedger::class)->balanceFor($this->customer));

        $quote = $this->quote();
        $this->assertSame(200000, $quote['reward_voucher']['amount_centimes']);
        $this->assertSame(1700000, $quote['payable_total_centimes']);

        $order = $this->place('v-order', payable: 1700000);
        $this->assertSame(200000, (int) $order->getAttribute('voucher_discount_centimes'));
        $this->assertSame(RewardVoucher::USED, RewardVoucher::query()->value('status'));

        app(OrderStateMachine::class)->transition($order->fresh(), OrderStatus::Cancelled, null, 'test', CancellationReason::CustomerCancelled);
        $this->assertSame(RewardVoucher::AVAILABLE, RewardVoucher::query()->value('status'));
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()?->status);
    }
}
