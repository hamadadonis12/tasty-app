<?php

declare(strict_types=1);

namespace Tests\Feature\Risk;

use App\Application\Orders\OrderStateMachine;
use App\Application\Risk\RiskRules;
use App\Domain\Accounts\Role;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Infrastructure\Payments\WebhookSignature;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DiscountCode;
use App\Models\Driver;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ReferralCode;
use App\Models\Restaurant;
use App\Models\RiskFlag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Trust and safety v2 (enterprise gaps B4): velocity rules with their
 * actions, blocks, promotion limits per phone and number, signed-in devices
 * with the new-device notice, made-up driver positions, and the risk page.
 */
final class TrustSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $burger;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true, 'orders.max_active_per_customer' => 20]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $rules */
    private function rules(array $rules): void
    {
        config(['risk' => array_replace_recursive((array) config('risk'), $rules)]);
    }

    private function customer(string $phone = '+243850000001'): Customer
    {
        $login = User::factory()->withRole(Role::Customer)->create();

        return Customer::factory()->create(['phone' => $phone, 'user_id' => $login->id]);
    }

    private function user(Customer $customer): User
    {
        return User::query()->findOrFail($customer->user_id);
    }

    /** @param  array<string, mixed>  $extra */
    private function place(Customer $customer, string $install = 'install-aaaa-0001', array $extra = [], array $headers = []): TestResponse
    {
        $address = CustomerAddress::query()->where('customer_id', $customer->id)->first()
            ?? CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $customer->id]);
        $lines = [['item_id' => $this->burger->public_id, 'quantity' => 1]];

        $this->forgetAuthenticatedUser();
        $quote = $this->actingAs($this->user($customer))->withHeaders(['X-Install-Id' => $install])
            ->postJson('/api/v1/customer/cart/validate', [
                'branch_id' => $this->branch->public_id, 'address_id' => $address->public_id, 'lines' => $lines,
            ] + array_intersect_key($extra, ['discount_code' => true]))->assertOk()->json('data');

        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->user($customer))
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'X-Install-Id' => $install, 'X-Platform' => 'android'] + $headers)
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $address->public_id,
                'lines' => $lines,
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $quote['total_centimes'],
                'client_payable_centimes' => $quote['payable_total_centimes'],
            ] + $extra);
    }

    private function decision(string $rule): ?object
    {
        return DB::table('risk_decisions')->where('rule', $rule)->orderByDesc('id')->first();
    }

    // --- Velocity -------------------------------------------------------------

    #[Test]
    public function too_many_code_requests_from_one_phone_are_blocked_and_written_down(): void
    {
        $this->rules(['velocity' => ['otp_requests' => ['device' => ['enabled' => true, 'max' => 2, 'window_minutes' => 60, 'action' => 'block']]]]);

        foreach (['0850000011', '0850000012'] as $phone) {
            $this->postJson('/api/v1/customer/auth/login/request', ['phone' => $phone, 'device' => ['install_id' => 'farm-phone-01', 'platform' => 'android']])
                ->assertOk();
        }

        $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000013', 'device' => ['install_id' => 'farm-phone-01', 'platform' => 'android']])
            ->assertStatus(403)->assertJsonPath('error.code', 'RISK_BLOCKED');

        $this->assertSame('block', $this->decision('velocity.otp_requests.device')?->action);
        $this->assertSame(2, DB::table('risk_events')->where('kind', 'otp_request')->count(), 'A refused request is not counted again.');

        // Another phone is not affected; nor is this one after the window.
        $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000014', 'device' => ['install_id' => 'other-phone-02', 'platform' => 'android']])->assertOk();
        Carbon::setTestNow(now()->addMinutes(61));
        $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000015', 'device' => ['install_id' => 'farm-phone-01', 'platform' => 'android']])->assertOk();
    }

    #[Test]
    public function sign_ups_are_counted_per_phone_and_a_fourth_account_is_refused(): void
    {
        $this->rules(['velocity' => ['signups' => ['device' => ['enabled' => true, 'max' => 1, 'window_minutes' => 1440, 'action' => 'block']]]]);
        $device = ['install_id' => 'signup-phone-1', 'platform' => 'android'];

        $begin = $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'Grâce', 'last_name' => 'Mutombo', 'email' => 'g@example.test', 'phone' => '0850000021', 'device' => $device,
        ])->assertCreated();
        $this->postJson('/api/v1/customer/auth/signup/verify', [
            'phone' => '+243850000021', 'code' => $begin->json('data.code'), 'device_name' => 'customer-app:signup-phone-1',
            'registration_id' => $begin->json('data.registration_id'), 'device' => $device,
        ])->assertCreated();

        $this->assertSame(1, DB::table('risk_events')->where('kind', 'signup')->where('install_id', 'signup-phone-1')->count());

        $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'Autre', 'last_name' => 'Compte', 'email' => 'o@example.test', 'phone' => '0850000022', 'device' => $device,
        ])->assertStatus(403)->assertJsonPath('error.code', 'RISK_BLOCKED');
    }

    #[Test]
    public function too_many_orders_from_one_phone_ask_for_a_code_and_the_code_lets_the_order_through(): void
    {
        $this->rules(['velocity' => ['orders' => [
            'device' => ['enabled' => true, 'max' => 1, 'window_minutes' => 60, 'action' => 'step_up'],
            'phone' => ['enabled' => false],
        ]]]);
        $customer = $this->customer();

        $this->place($customer)->assertCreated();
        $this->place($customer)->assertStatus(403)->assertJsonPath('error.code', 'STEP_UP_REQUIRED');
        $this->assertSame(1, Order::query()->count());
        $this->assertSame('asked', $this->decision('velocity.orders.device')?->outcome);

        // A code to the account's own phone, then a pass for one order.
        $this->forgetAuthenticatedUser();
        $code = $this->actingAs($this->user($customer))->postJson('/api/v1/customer/step-up/request')->assertStatus(202)->json('data.code');
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->user($customer))->postJson('/api/v1/customer/step-up/verify', ['code' => '000000'])->assertStatus(422);
        $this->forgetAuthenticatedUser();
        $pass = $this->actingAs($this->user($customer))->postJson('/api/v1/customer/step-up/verify', ['code' => $code])->assertOk()->json('data.step_up_token');

        $this->place($customer, headers: ['X-Step-Up-Token' => $pass])->assertCreated();
        $this->assertSame('passed', $this->decision('velocity.orders.device')?->outcome);

        // Used once: the next order over the limit asks again.
        $this->place($customer, headers: ['X-Step-Up-Token' => $pass])->assertStatus(403)->assertJsonPath('error.code', 'STEP_UP_REQUIRED');

        // A pass belongs to its own account.
        $other = $this->customer('+243850000002');
        $this->place($other, 'install-bbbb-0002')->assertCreated();
        $this->place($other, 'install-bbbb-0002', headers: ['X-Step-Up-Token' => $pass])->assertStatus(403);
    }

    #[Test]
    public function a_hold_rule_takes_the_order_but_keeps_it_from_drivers_with_a_flag(): void
    {
        $this->rules(['velocity' => ['orders' => ['phone' => ['enabled' => true, 'max' => 1, 'window_minutes' => 60, 'action' => 'hold'], 'device' => ['enabled' => false]]]]);
        $customer = $this->customer();

        $this->place($customer)->assertCreated();
        $this->place($customer, 'install-cccc-0003')->assertCreated();

        $held = Order::query()->orderByDesc('id')->firstOrFail();
        $this->assertTrue($held->isOnRiskHold());
        $flag = RiskFlag::query()->sole();
        $this->assertSame('velocity', $flag->rule);
        $this->assertSame($held->id, $flag->order_id);
        $this->assertSame('velocity.orders.phone', $flag->details['rules'][0]['rule']);
        $this->assertSame('install-cccc-0003', $flag->details['install_id']);
        $this->assertSame('held', $this->decision('velocity.orders.phone')?->outcome);
        $this->assertFalse(Order::query()->orderBy('id')->firstOrFail()->isOnRiskHold());
    }

    #[Test]
    public function a_block_rule_refuses_the_order_and_flags_the_customer(): void
    {
        $this->rules(['velocity' => ['orders' => ['device' => ['enabled' => true, 'max' => 1, 'window_minutes' => 60, 'action' => 'block'], 'phone' => ['enabled' => false]]]]);
        $customer = $this->customer();

        $this->place($customer)->assertCreated();
        $this->place($customer)->assertStatus(403)->assertJsonPath('error.code', 'RISK_BLOCKED');

        $this->assertSame(1, Order::query()->count());
        $this->assertSame('velocity', RiskFlag::query()->sole()->rule);
        $this->assertSame('refused', $this->decision('velocity.orders.device')?->outcome, 'Kept although the order was refused.');
    }

    #[Test]
    public function a_watch_only_rule_lets_the_order_through_and_writes_it_down(): void
    {
        $this->rules(['velocity' => ['orders' => ['device' => ['enabled' => true, 'max' => 1, 'window_minutes' => 60, 'action' => 'allow'], 'phone' => ['enabled' => false]]]]);
        $customer = $this->customer();

        $this->place($customer)->assertCreated();
        $this->place($customer)->assertCreated();

        $this->assertSame('watched', $this->decision('velocity.orders.device')?->outcome);
        $this->assertSame(0, RiskFlag::query()->count());
    }

    #[Test]
    public function cancellations_and_failed_payments_are_counted_against_the_phone_the_order_came_from(): void
    {
        $customer = $this->customer();
        $this->place($customer, 'install-dddd-0004')->assertCreated();
        $order = Order::query()->sole();

        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'Changed my mind', CancellationReason::CustomerCancelled);

        $cancelled = DB::table('risk_events')->where('kind', 'order_cancelled')->sole();
        $this->assertSame('install-dddd-0004', $cancelled->install_id);
        $this->assertSame($order->id, (int) $cancelled->order_id);

        $this->place($customer, 'install-dddd-0004', ['payment_method' => 'mpesa'])->assertCreated();
        $paid = Order::query()->orderByDesc('id')->firstOrFail();
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->user($customer))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$paid->public_id}/payments", ['phone' => '0890001234'])->assertCreated();
        $payment = Payment::query()->sole();

        $body = (string) json_encode(['event_id' => (string) Str::uuid(), 'reference' => $payment->provider_reference, 'outcome' => 'failed',
            'amount_centimes' => $payment->amount_centimes, 'currency' => $payment->currency]);
        $this->call('POST', '/api/v1/payments/webhooks/simulated', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TASTYLIFE_SIGNATURE' => WebhookSignature::sign($body, (string) config('payments.simulated.webhook_secret')),
        ], $body)->assertOk();

        $failed = DB::table('risk_events')->where('kind', 'payment_failed')->sole();
        $this->assertSame('install-dddd-0004', $failed->install_id);
        $this->assertSame($paid->id, (int) $failed->order_id);
    }

    // --- Blocks ---------------------------------------------------------------

    #[Test]
    public function an_administrator_blocks_a_customer_number_from_a_flag_and_lifts_it(): void
    {
        $customer = $this->customer('+243850000031');
        $flag = app(RiskRules::class)->flagCustomer('velocity', $customer->id, null, ['install_id' => 'flagged-phone-1']);

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/risk/flags/{$flag->public_id}/block", ['type' => 'phone', 'reason' => 'Serial first-order abuse'])
            ->assertCreated()->assertJsonPath('data.label', '••••0031')->assertJsonPath('data.live', true);

        $this->forgetAuthenticatedUser();
        $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000031'])
            ->assertStatus(403)->assertJsonPath('error.code', 'RISK_BLOCKED');
        $this->place($customer)->assertStatus(403)->assertJsonPath('error.code', 'RISK_BLOCKED');

        // The phone too.
        $this->flushHeaders();
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/risk/flags/{$flag->public_id}/block", ['type' => 'device', 'reason' => 'Same phone', 'days' => 7])
            ->assertCreated();
        $this->forgetAuthenticatedUser();
        $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000099', 'device' => ['install_id' => 'flagged-phone-1', 'platform' => 'android']])
            ->assertStatus(403);

        $this->forgetAuthenticatedUser();
        $blocks = $this->actingAs($this->admin)->getJson('/api/v1/admin/risk/blocks?live=1')->assertOk()->json('data');
        $this->assertCount(2, $blocks);
        $phoneBlock = collect($blocks)->firstWhere('type', 'phone');

        $this->postJson("/api/v1/admin/risk/blocks/{$phoneBlock['id']}/lift", ['note' => 'Spoke to them'])->assertOk()->assertJsonPath('data.live', false);
        $this->postJson("/api/v1/admin/risk/blocks/{$phoneBlock['id']}/lift")->assertStatus(409);

        $this->forgetAuthenticatedUser();
        $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000031'])->assertOk();

        $this->assertTrue(AuditLog::query()->where('action', 'risk.block.created')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'risk.block.lifted')->exists());

        // A device block runs out.
        Carbon::setTestNow(now()->addDays(8));
        $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000098', 'device' => ['install_id' => 'flagged-phone-1', 'platform' => 'android']])->assertOk();
    }

    // --- Promotion limits -------------------------------------------------------

    #[Test]
    public function a_second_account_on_the_same_phone_cannot_use_the_same_code_until_the_first_order_is_cancelled(): void
    {
        DiscountCode::factory()->create(['code' => 'WELCOME10', 'max_uses_per_customer' => 1, 'active' => true, 'starts_at' => now()->subDay()]);
        $first = $this->customer('+243850000041');
        $second = $this->customer('+243850000042');

        $this->place($first, 'shared-phone-01', ['discount_code' => 'WELCOME10'])->assertCreated();

        // Refused already when the cart is priced, and again at placement.
        $this->forgetAuthenticatedUser();
        $address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $second->id]);
        $this->actingAs($this->user($second))->withHeader('X-Install-Id', 'shared-phone-01')
            ->postJson('/api/v1/customer/cart/validate', ['branch_id' => $this->branch->public_id, 'address_id' => $address->public_id,
                'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]], 'discount_code' => 'WELCOME10'])
            ->assertOk()->assertJsonPath('data.discount.reason', 'device_limit');

        // Another phone is fine.
        $this->place($second, 'own-phone-0002', ['discount_code' => 'WELCOME10'])->assertCreated();

        // A third account on the shared phone, once the first order is cancelled.
        $third = $this->customer('+243850000043');
        app(OrderStateMachine::class)->transition(Order::query()->where('customer_id', $first->id)->sole(), OrderStatus::Cancelled, null, 'Changed my mind', CancellationReason::CustomerCancelled);
        $this->place($third, 'shared-phone-01', ['discount_code' => 'WELCOME10'])->assertCreated();
        $this->assertSame('released', DB::table('promo_uses')->where('customer_id', $first->id)->where('kind', 'discount_code')->value('status'));
    }

    #[Test]
    public function a_first_order_code_is_limited_across_codes_per_phone_number(): void
    {
        DiscountCode::factory()->create(['code' => 'FIRST1', 'first_order_only' => true, 'max_uses_per_customer' => 1, 'active' => true, 'starts_at' => now()->subDay()]);
        DiscountCode::factory()->create(['code' => 'FIRST2', 'first_order_only' => true, 'max_uses_per_customer' => 1, 'active' => true, 'starts_at' => now()->subDay()]);

        $old = $this->customer('+243850000051');
        $this->place($old, 'phone-old-0001', ['discount_code' => 'FIRST1'])->assertCreated();

        // The account was deleted and opened again with the same number:
        // simulated by moving the first account off that number.
        $old->forceFill(['phone' => '+243850000059'])->save();
        $again = $this->customer('+243850000051');

        $this->place($again, 'phone-new-0002', ['discount_code' => 'FIRST2'])
            ->assertStatus(422)->assertJsonPath('error.code', 'DISCOUNT_CODE_INVALID')->assertJsonPath('error.details.reason', 'phone_limit');
    }

    #[Test]
    public function a_mobile_money_number_pays_for_one_account_s_offer_only(): void
    {
        DiscountCode::factory()->create(['code' => 'MOMO', 'max_uses_per_customer' => 1, 'active' => true, 'starts_at' => now()->subDay()]);
        $first = $this->customer('+243850000061');
        $second = $this->customer('+243850000062');

        $this->place($first, 'phone-mm-0001', ['discount_code' => 'MOMO', 'payment_method' => 'mpesa'])->assertCreated();
        $this->place($second, 'phone-mm-0002', ['discount_code' => 'MOMO', 'payment_method' => 'mpesa'])->assertCreated();
        [$a, $b] = Order::query()->orderBy('id')->get()->all();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->user($first))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$a->public_id}/payments", ['phone' => '0890007777'])->assertCreated();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->user($second))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$b->public_id}/payments", ['phone' => '0890007777'])
            ->assertStatus(409)->assertJsonPath('error.details.hint', 'promo_payment_limit');

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->user($second))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$b->public_id}/payments", ['phone' => '0890008888'])->assertCreated();
    }

    #[Test]
    public function a_referral_code_cannot_be_used_on_the_phone_of_the_account_that_shared_it(): void
    {
        $referrer = $this->customer('+243850000071');
        $referee = $this->customer('+243850000072');
        $referee->forceFill(['created_at' => now()])->save();
        ReferralCode::query()->create(['customer_id' => $referrer->id, 'code' => 'FRIEND22']);

        foreach ([[$referrer, 'same-phone-007'], [$referee, 'same-phone-007']] as [$customer, $install]) {
            DB::table('device_accounts')->insert(['app' => 'customer', 'install_id' => $install, 'user_id' => $customer->user_id,
                'first_seen_at' => now(), 'last_seen_at' => now()]);
        }

        $this->actingAs($this->user($referee))->withHeader('X-Install-Id', 'same-phone-007')
            ->postJson('/api/v1/customer/referral', ['code' => 'FRIEND22'])
            ->assertStatus(422)->assertJsonPath('error.code', 'REFERRAL_NOT_ALLOWED')->assertJsonPath('error.details.reason', 'same_device');
    }

    // --- Signed-in devices ----------------------------------------------------

    #[Test]
    public function a_new_phone_is_told_to_the_customer_and_the_other_phones_can_be_signed_out(): void
    {
        $begin = $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'Grâce', 'last_name' => 'Mutombo', 'email' => 'g@example.test', 'phone' => '0850000081',
        ])->assertCreated();
        $first = $this->postJson('/api/v1/customer/auth/signup/verify', [
            'phone' => '+243850000081', 'code' => $begin->json('data.code'), 'device_name' => 'customer-app:phone-one-0001',
            'registration_id' => $begin->json('data.registration_id'),
            'device' => ['install_id' => 'phone-one-0001', 'platform' => 'android', 'model' => 'Tecno Spark 10'],
        ])->assertCreated()->json('data.token');

        // The first phone: nothing to tell.
        $this->assertSame(0, DB::table('user_notifications')->count());

        $code = $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000081'])->json('data.code');
        $second = $this->postJson('/api/v1/customer/auth/login/verify', [
            'phone' => '+243850000081', 'code' => $code, 'device_name' => 'customer-app:phone-two-0002',
            'device' => ['install_id' => 'phone-two-0002', 'platform' => 'ios', 'model' => 'iPhone 13'],
        ])->assertOk()->json('data.token');

        $notice = DB::table('user_notifications')->sole();
        $this->assertSame('account.new_device', $notice->type);
        $this->assertSame('iPhone 13', json_decode((string) $notice->replace, true)['device']);

        // Signing in again on a known phone says nothing new.
        $code = $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000081'])->json('data.code');
        $second = $this->postJson('/api/v1/customer/auth/login/verify', [
            'phone' => '+243850000081', 'code' => $code, 'device_name' => 'customer-app:phone-two-0002',
            'device' => ['install_id' => 'phone-two-0002', 'platform' => 'ios', 'model' => 'iPhone 13'],
        ])->assertOk()->json('data.token');
        $this->assertSame(1, DB::table('user_notifications')->count());

        $this->forgetAuthenticatedUser();
        $list = $this->withToken($second)->getJson('/api/v1/customer/sessions')->assertOk()->json('data');
        $this->assertCount(2, $list);
        $this->assertSame(['iPhone 13', 'Tecno Spark 10'], array_column($list, 'name'));
        $this->assertSame([true, false], array_column($list, 'current'));

        $this->forgetAuthenticatedUser();
        $this->withToken($second)->deleteJson('/api/v1/customer/sessions/'.$list[0]['id'])->assertNotFound();

        $this->forgetAuthenticatedUser();
        $this->withToken($second)->postJson('/api/v1/customer/sessions/sign-out-others')->assertOk()->assertJsonPath('data.signed_out', 1);

        $this->forgetAuthenticatedUser();
        $this->withToken($first)->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->forgetAuthenticatedUser();
        $this->withToken($second)->getJson('/api/v1/customer/sessions')->assertOk()->assertJsonCount(1, 'data');
        $this->assertTrue(AuditLog::query()->where('action', 'auth.other_sessions_revoked')->exists());
    }

    // --- Driver positions -------------------------------------------------------

    #[Test]
    public function made_up_driver_positions_are_never_used_and_enough_of_them_flag_the_driver(): void
    {
        $this->rules(['mock_location' => ['enabled' => true, 'count' => 2, 'window_minutes' => 60]]);
        $driver = Driver::factory()->readyInGombe()->create();
        $login = User::query()->findOrFail($driver->user_id);

        $this->actingAs($login)->postJson('/api/v1/driver/location', ['lat' => -4.32, 'lng' => 15.31, 'is_simulated' => true])
            ->assertOk()->assertJsonPath('data.accepted', false)->assertJsonPath('data.rejected_because', 'mocked_location');
        $this->assertSame(0, RiskFlag::query()->count());

        $this->actingAs($login)->postJson('/api/v1/driver/location', ['lat' => -4.32, 'lng' => 15.31, 'is_mocked' => true])
            ->assertOk()->assertJsonPath('data.accepted', false);

        $flag = RiskFlag::query()->sole();
        $this->assertSame('mock_location', $flag->rule);
        $this->assertSame($driver->id, $flag->driver_id);
        $this->assertSame(2, $flag->details['positions']);
        $this->assertSame('android_mock', $flag->details['source']);
    }

    // --- The risk page ----------------------------------------------------------

    #[Test]
    public function the_rules_editor_saves_typed_values_audited_and_refuses_actions_a_rule_cannot_take(): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/admin/risk/rules')->assertOk()
            ->assertJsonPath('data.velocity.orders.device.action', 'step_up')
            ->assertJsonPath('data.velocity_actions.signups', ['allow', 'block'])
            ->assertJsonPath('data.integrity_configured', false)
            ->assertJsonMissingPath('data.promo_limits.voucher');

        $this->putJson('/api/v1/admin/risk/rules', ['velocity' => ['signups' => ['device' => ['action' => 'hold']]]])->assertStatus(422);

        $this->putJson('/api/v1/admin/risk/rules', [
            'velocity' => ['orders' => ['device' => ['max' => '3', 'enabled' => '1', 'action' => 'block']]],
            'promo_limits' => ['referral' => ['accounts_per_device' => '2']],
            'app_integrity' => ['failed_action' => 'block'],
        ])->assertOk()
            ->assertJsonPath('data.velocity.orders.device.max', 3)
            ->assertJsonPath('data.velocity.orders.device.action', 'block')
            ->assertJsonPath('data.velocity.orders.device.window_minutes', 60)
            ->assertJsonPath('data.promo_limits.referral.accounts_per_device', 2)
            ->assertJsonPath('data.app_integrity.failed_action', 'block');

        // The older thresholds are still there.
        $this->getJson('/api/v1/admin/risk/settings')->assertOk()->assertJsonPath('data.shared_device.accounts', 3);
        $this->assertTrue(AuditLog::query()->where('action', 'settings.risk.changed')->exists());
    }

    #[Test]
    public function the_decisions_list_shows_what_the_rules_did_newest_first(): void
    {
        $this->rules(['velocity' => ['orders' => ['device' => ['enabled' => true, 'max' => 1, 'window_minutes' => 60, 'action' => 'block'], 'phone' => ['enabled' => false]]]]);
        $customer = $this->customer();
        $this->place($customer)->assertCreated();
        $this->place($customer)->assertStatus(403);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->getJson('/api/v1/admin/risk/decisions?action=block')->assertOk()
            ->assertJsonPath('data.0.rule', 'velocity.orders.device')
            ->assertJsonPath('data.0.checkpoint', 'checkout')
            ->assertJsonPath('data.0.details.count', 1)
            ->assertJsonPath('data.0.details.device', 'instal…');

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->user($customer))->getJson('/api/v1/admin/risk/decisions')->assertForbidden();
    }

    #[Test]
    public function old_counts_are_pruned(): void
    {
        DB::table('risk_events')->insert([
            ['kind' => 'otp_request', 'install_id' => 'old-phone-01', 'occurred_at' => now()->subDays(100)],
            ['kind' => 'otp_request', 'install_id' => 'new-phone-01', 'occurred_at' => now()->subDay()],
        ]);

        $this->artisan('risk:prune')->assertSuccessful();

        $this->assertSame(['new-phone-01'], DB::table('risk_events')->pluck('install_id')->all());
    }
}
