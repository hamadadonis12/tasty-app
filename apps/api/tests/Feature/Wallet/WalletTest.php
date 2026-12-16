<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Application\Payments\PaymentService;
use App\Application\Wallet\WalletCards;
use App\Application\Wallet\WalletLedger;
use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Role;
use App\Domain\Payments\CardGateway;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Shared\Exceptions\DomainException;
use App\Infrastructure\Payments\SimulatedCardGateway;
use App\Infrastructure\Payments\SimulatedPaymentGateway;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\RiskFlag;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletCard;
use App\Models\WalletEntry;
use App\Models\WalletTransaction;
use App\Models\WalletTransfer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The customer wallet (docs/ops/wallet.md): switches, top-ups through the
 * payment provider, the ledger, transfers with their code and limits,
 * paying at checkout, refunds back to the wallet, and finance's tools.
 */
final class WalletTest extends TestCase
{
    use RefreshDatabase;

    private Customer $alice;

    private Customer $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00:00', 'UTC'));
        config([
            'otp.expose_in_responses' => true,
            'payments.gateway' => 'simulated',
            'wallet.enabled' => true,
            'wallet.topups_enabled' => true,
            'wallet.transfers_enabled' => true,
        ]);

        $this->alice = $this->customer('+243850000001', 'Alice', 'Mbuyi');
        $this->bob = $this->customer('+243850000002', 'Bob', 'Kalala');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customer(string $phone, string $first, string $last): Customer
    {
        $login = User::factory()->withRole(Role::Customer)->create();

        return Customer::factory()->create([
            'phone' => $phone,
            'user_id' => $login->id,
            'first_name' => $first,
            'last_name' => $last,
            'phone_verified_at' => now()->subMonth(),
            'created_at' => now()->subMonth(),
        ]);
    }

    private function as(Customer $customer): static
    {
        $this->forgetAuthenticatedUser();
        $this->flushHeaders();

        return $this->actingAs(User::query()->findOrFail($customer->user_id));
    }

    /** Money into a wallet the way finance would, through the ledger. */
    private function fund(Customer $customer, int $amount): void
    {
        $ledger = app(WalletLedger::class);
        $ledger->post(WalletTransaction::ADJUSTMENT, 'fund-'.Str::uuid(), 'CDF', [
            [$ledger->customerAccount((int) $customer->id), $amount],
            [$ledger->platformAccount(WalletAccount::ADJUSTMENTS), -$amount],
        ]);
    }

    private function balance(Customer $customer): int
    {
        return app(WalletLedger::class)->balanceFor((int) $customer->id);
    }

    private function send(Customer $from, string $phone, int $amount, ?string $key = null): TestResponse
    {
        return $this->as($from)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->postJson('/api/v1/customer/wallet/transfers', ['phone' => $phone, 'amount_centimes' => $amount, 'note' => 'Pour le repas']);
    }

    private function sendAndConfirm(Customer $from, string $phone, int $amount): TestResponse
    {
        $prepared = $this->send($from, $phone, $amount)->assertCreated()->json('data');

        return $this->as($from)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/wallet/transfers/'.$prepared['transfer']['id'].'/confirm', ['code' => $prepared['confirmation']['code']]);
    }

    // --- Switches ------------------------------------------------------------

    #[Test]
    public function everything_is_off_by_default_and_each_switch_is_honoured(): void
    {
        config(['wallet.enabled' => false]);

        $this->as($this->alice)->getJson('/api/v1/customer/wallet')->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.can_send', false);
        $this->as($this->alice)->getJson('/api/v1/customer/wallet/history')->assertStatus(409)->assertJsonPath('error.code', 'WALLET_UNAVAILABLE');

        config(['wallet.enabled' => true, 'wallet.topups_enabled' => false, 'wallet.transfers_enabled' => false]);
        $this->as($this->alice)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/customer/wallet/top-ups', [
            'amount_centimes' => 500_000, 'method' => 'mpesa', 'phone' => '0850000001',
        ])->assertStatus(409)->assertJsonPath('error.code', 'WALLET_UNAVAILABLE');
        $this->send($this->alice, '0850000002', 100_000)->assertStatus(409)->assertJsonPath('error.code', 'WALLET_UNAVAILABLE');

        // The shipped defaults: every switch off.
        $defaults = include dirname(__DIR__, 3).'/config/wallet.php';
        $this->assertFalse($defaults['topups_enabled']);
        $this->assertFalse($defaults['transfers_enabled']);
    }

    #[Test]
    public function signed_out_visitors_cannot_see_a_wallet(): void
    {
        $this->getJson('/api/v1/customer/wallet')->assertUnauthorized();
    }

    // --- Top-ups -------------------------------------------------------------

    #[Test]
    public function a_mobile_money_top_up_is_credited_once_when_the_provider_confirms(): void
    {
        $started = $this->as($this->alice)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/customer/wallet/top-ups', [
            'amount_centimes' => 500_000, 'method' => 'mpesa', 'phone' => '0850000001',
        ])->assertCreated()->assertJsonPath('data.status', 'processing')->json('data');

        // Nothing before the provider says so.
        $this->assertSame(0, $this->balance($this->alice));

        $payment = Payment::query()->where('public_id', $started['payment_id'])->firstOrFail();
        $this->assertNull($payment->order_id);
        $this->assertSame(Payment::FOR_WALLET_TOPUP, $payment->getAttribute('purpose'));

        /** @var SimulatedPaymentGateway $gateway */
        $gateway = app(PaymentGateway::class);
        $callback = $gateway->callbackFor($payment, 'succeeded');
        $this->postJson('/api/v1/payments/webhooks/simulated', json_decode($callback['body'], true), ['X-TastyLife-Signature' => $callback['headers']['x-tastylife-signature']])->assertOk();

        $this->assertSame(500_000, $this->balance($this->alice));

        // The same success again, under a new event id: still credited once.
        $again = $gateway->callbackFor($payment, 'succeeded');
        app(PaymentService::class)->applyCallback('simulated', $again['body'], $again['headers']);
        $this->assertSame(500_000, $this->balance($this->alice));
        $this->assertSame(1, WalletTransaction::query()->where('type', 'topup')->count());

        $this->as($this->alice)->getJson('/api/v1/customer/wallet/top-ups/'.$payment->public_id)->assertOk()
            ->assertJsonPath('data.credited', true)->assertJsonPath('data.balance_centimes', 500_000);
        $this->assertSame([], app(WalletLedger::class)->check());
    }

    #[Test]
    public function top_up_limits_are_checked(): void
    {
        $this->as($this->alice)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/customer/wallet/top-ups', [
            'amount_centimes' => 50, 'method' => 'mpesa', 'phone' => '0850000001',
        ])->assertStatus(409)->assertJsonPath('error.code', 'WALLET_LIMIT_REACHED')->assertJsonPath('error.details.limit', 'topup_min');

        config(['wallet.max_balance_centimes' => 1_000_000]);
        $this->fund($this->alice, 900_000);
        $this->as($this->alice)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/customer/wallet/top-ups', [
            'amount_centimes' => 200_000, 'method' => 'mpesa', 'phone' => '0850000001',
        ])->assertStatus(409)->assertJsonPath('error.details.limit', 'max_balance');
    }

    // --- The ledger ----------------------------------------------------------

    #[Test]
    public function the_ledger_balances_refuses_overdrafts_and_is_written_once(): void
    {
        $this->fund($this->alice, 300_000);
        $ledger = app(WalletLedger::class);

        try {
            $ledger->post(WalletTransaction::ADJUSTMENT, 'too-much', 'CDF', [
                [$ledger->customerAccount((int) $this->alice->id), -400_000],
                [$ledger->platformAccount(WalletAccount::ADJUSTMENTS), 400_000],
            ]);
            $this->fail('An overdraft was allowed.');
        } catch (DomainException $e) {
            $this->assertSame('WALLET_INSUFFICIENT_FUNDS', $e->errorCode->value);
        }

        $this->assertSame(300_000, $this->balance($this->alice));
        $this->assertSame(0, (int) WalletEntry::query()->sum('amount_centimes'));
        $this->assertSame([], $ledger->check());

        // The database itself refuses to change a written line.
        $this->expectException(QueryException::class);
        DB::table('wallet_entries')->update(['amount_centimes' => 1]);
    }

    #[Test]
    public function an_idempotency_key_moves_money_once_and_cannot_be_reused_for_something_else(): void
    {
        $ledger = app(WalletLedger::class);
        $lines = fn (int $amount): array => [
            [$ledger->customerAccount((int) $this->alice->id), $amount],
            [$ledger->platformAccount(WalletAccount::ADJUSTMENTS), -$amount],
        ];

        $first = $ledger->post(WalletTransaction::ADJUSTMENT, 'same-key', 'CDF', $lines(100_000));
        $second = $ledger->post(WalletTransaction::ADJUSTMENT, 'same-key', 'CDF', $lines(100_000));

        $this->assertSame($first->id, $second->id);
        $this->assertSame(100_000, $this->balance($this->alice));

        try {
            $ledger->post(WalletTransaction::ADJUSTMENT, 'same-key', 'CDF', $lines(200_000));
            $this->fail('A used key moved different money.');
        } catch (DomainException $e) {
            $this->assertSame('IDEMPOTENCY_KEY_REUSED', $e->errorCode->value);
        }
        $this->assertSame(100_000, $this->balance($this->alice));
    }

    // --- Transfers -----------------------------------------------------------

    #[Test]
    public function a_transfer_shows_a_masked_recipient_needs_the_code_and_tells_both_sides(): void
    {
        $this->fund($this->alice, 1_000_000);

        $this->as($this->alice)->postJson('/api/v1/customer/wallet/recipient', ['phone' => '085 000 0002'])->assertOk()
            ->assertJsonPath('data.name', 'Bob K.')
            ->assertJsonMissing(['phone' => '+243850000002']);

        $prepared = $this->send($this->alice, '0850000002', 250_000)->assertCreated()
            ->assertJsonPath('data.recipient.name', 'Bob K.')
            ->assertJsonPath('data.transfer.status', 'awaiting_confirmation')
            ->json('data');

        // Nothing moves before the code.
        $this->assertSame(1_000_000, $this->balance($this->alice));

        $wrong = $prepared['confirmation']['code'] === '000000' ? '111111' : '000000';
        $this->as($this->alice)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/wallet/transfers/'.$prepared['transfer']['id'].'/confirm', ['code' => $wrong])
            ->assertStatus(422);
        $this->assertSame(1, WalletTransfer::query()->where('public_id', $prepared['transfer']['id'])->value('confirm_attempts'));

        $this->as($this->alice)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/wallet/transfers/'.$prepared['transfer']['id'].'/confirm', ['code' => $prepared['confirmation']['code']])
            ->assertOk()->assertJsonPath('data.transfer.status', 'completed')->assertJsonPath('data.balance_centimes', 750_000);

        $this->assertSame(250_000, $this->balance($this->bob));
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->alice->user_id]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->bob->user_id]);
        $this->assertTrue(AuditLog::query()->where('action', 'wallet.transfer_sent')->exists());

        $this->as($this->bob)->getJson('/api/v1/customer/wallet/history?kind=received')->assertOk()
            ->assertJsonPath('data.0.kind', 'received')
            ->assertJsonPath('data.0.transfer.other_person.name', 'Alice M.')
            ->assertJsonPath('data.0.transfer.note', 'Pour le repas');
    }

    #[Test]
    public function transfers_refuse_self_unknown_numbers_and_more_than_the_balance(): void
    {
        $this->fund($this->alice, 100_000);

        $this->send($this->alice, '0850000001', 50_000)->assertStatus(422);
        $this->send($this->alice, '0899999999', 50_000)->assertStatus(404);
        $this->send($this->alice, '0850000002', 200_000)->assertStatus(409)->assertJsonPath('error.code', 'WALLET_INSUFFICIENT_FUNDS');
    }

    #[Test]
    public function transfer_limits_per_transfer_day_and_hour_are_enforced(): void
    {
        $this->fund($this->alice, 50_000_000);

        config(['wallet.transfer.max_centimes' => 1_000_000]);
        $this->send($this->alice, '0850000002', 2_000_000)->assertStatus(409)->assertJsonPath('error.details.limit', 'transfer_max');

        config(['wallet.transfer.daily_max_centimes' => 1_500_000]);
        $this->sendAndConfirm($this->alice, '0850000002', 1_000_000)->assertOk();
        $this->send($this->alice, '0850000002', 600_000)->assertStatus(409)->assertJsonPath('error.details.limit', 'daily_max');

        config(['wallet.transfer.daily_max_centimes' => 50_000_000, 'wallet.transfer.hourly_count' => 2]);
        $this->sendAndConfirm($this->alice, '0850000002', 100_000)->assertOk();
        $this->send($this->alice, '0850000002', 100_000)->assertStatus(409)->assertJsonPath('error.details.limit', 'hourly_count');

        // Too many too fast is on the risk page.
        $this->assertTrue(RiskFlag::query()->where('rule', 'wallet_velocity')->where('customer_id', $this->alice->id)->exists());
    }

    #[Test]
    public function a_new_account_cannot_send_money_yet(): void
    {
        $this->alice->forceFill(['created_at' => now()->subHour()])->save();
        $this->fund($this->alice, 1_000_000);

        $this->send($this->alice, '0850000002', 100_000)->assertStatus(409)->assertJsonPath('error.details.limit', 'account_too_new');
    }

    #[Test]
    public function only_finance_can_reverse_a_transfer_and_it_is_audited(): void
    {
        $this->fund($this->alice, 1_000_000);
        $this->sendAndConfirm($this->alice, '0850000002', 400_000)->assertOk();
        $transfer = WalletTransfer::query()->firstOrFail();

        $support = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $this->forgetAuthenticatedUser();
        $this->flushHeaders();
        $this->actingAs($support)->postJson('/api/v1/admin/wallet/transfers/'.$transfer->public_id.'/reverse', ['reason' => 'Sent by mistake'])->assertForbidden();

        $finance = User::factory()->adminWith(AdminRole::Finance)->create();
        $this->forgetAuthenticatedUser();
        $this->flushHeaders();
        $this->actingAs($finance)->postJson('/api/v1/admin/wallet/transfers/'.$transfer->public_id.'/reverse', ['reason' => 'Sent by mistake'])
            ->assertOk()->assertJsonPath('data.status', 'reversed');

        $this->assertSame(1_000_000, $this->balance($this->alice));
        $this->assertSame(0, $this->balance($this->bob));
        $this->assertTrue(AuditLog::query()->where('action', 'wallet.transfer_reversed')->exists());

        // Customers have no way to reverse: there is no such route for them.
        $this->as($this->alice)->postJson('/api/v1/admin/wallet/transfers/'.$transfer->public_id.'/reverse', ['reason' => 'Please'])->assertForbidden();
    }

    // --- Checkout and refunds ------------------------------------------------

    /** @return array{0: Branch, 1: MenuItem, 2: CustomerAddress} */
    private function restaurant(): array
    {
        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $branch->id]);
        }
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'name' => 'Lab Classic', 'price_centimes' => 850000]);
        $address = CustomerAddress::factory()->at(-4.3167, 15.3000)->create(['customer_id' => $this->alice->id]);

        return [$branch, $burger, $address];
    }

    /** @param  array<string, mixed>  $extra */
    private function checkout(array $extra): TestResponse
    {
        [$branch, $burger, $address] = $this->restaurant();
        $lines = [['item_id' => $burger->public_id, 'quantity' => 1]];
        $quote = $this->as($this->alice)->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $branch->public_id, 'address_id' => $address->public_id, 'lines' => $lines,
        ])->assertOk()->json('data');

        return $this->as($this->alice)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/customer/orders', [
            'branch_id' => $branch->public_id,
            'address_id' => $address->public_id,
            'lines' => $lines,
            'quote_id' => $quote['quote']['id'],
            'client_total_centimes' => $quote['total_centimes'],
            'client_payable_centimes' => $quote['payable_total_centimes'],
        ] + array_map(fn ($v) => $v === 'PAYABLE' ? $quote['payable_total_centimes'] : $v, $extra));
    }

    #[Test]
    public function an_order_paid_in_full_from_the_wallet_is_paid_and_cancelling_it_puts_the_money_back(): void
    {
        $this->fund($this->alice, 20_000_000);

        $order = $this->checkout(['payment_method' => 'cash', 'wallet_centimes' => 'PAYABLE'])->assertCreated()
            ->assertJsonPath('data.left_to_pay_centimes', 0)->json('data');
        $model = Order::query()->where('public_id', $order['id'])->firstOrFail();

        $this->assertSame((int) $model->total_centimes, $model->walletPaid());
        $this->assertNotNull($model->paid_at);
        $this->assertSame(0, $model->cashToCollect());
        $this->assertSame(20_000_000 - $model->walletPaid(), $this->balance($this->alice));

        $this->as($this->alice)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders/'.$order['id'].'/cancel', ['reason' => 'changed_mind'])->assertOk();

        $this->assertSame(20_000_000, $this->balance($this->alice));
        $this->assertSame(1, WalletTransaction::query()->where('type', 'order_refund')->count());
        $this->assertSame([], app(WalletLedger::class)->check());
    }

    #[Test]
    public function part_from_the_wallet_leaves_the_rest_in_cash_or_mobile_money(): void
    {
        $this->fund($this->alice, 300_000);

        $order = $this->checkout(['payment_method' => 'cash', 'wallet_centimes' => 300_000])->assertCreated()->json('data');
        $model = Order::query()->where('public_id', $order['id'])->firstOrFail();

        $this->assertSame(300_000, $model->walletPaid());
        $this->assertSame((int) $model->total_centimes - 300_000, $model->cashToCollect());
        $this->assertSame((int) $model->total_centimes - 300_000, $order['left_to_pay_centimes']);
        $this->assertSame(0, $this->balance($this->alice));
    }

    #[Test]
    public function a_mobile_money_payment_charges_only_what_the_wallet_did_not_cover(): void
    {
        $this->fund($this->alice, 300_000);

        $order = $this->checkout(['payment_method' => 'mpesa', 'wallet_centimes' => 300_000])->assertCreated()->json('data');
        $model = Order::query()->where('public_id', $order['id'])->firstOrFail();
        $this->assertNull($model->paid_at);

        $payment = app(PaymentService::class)->start($model, $this->alice, null, '0850000001');
        $this->assertSame((int) $model->total_centimes + (int) $model->tip_centimes - 300_000, (int) $payment->amount_centimes);
    }

    #[Test]
    public function an_order_is_not_placed_when_the_wallet_is_short_or_off(): void
    {
        $this->fund($this->alice, 100_000);

        $this->checkout(['payment_method' => 'cash', 'wallet_centimes' => 200_000])->assertStatus(409)->assertJsonPath('error.code', 'WALLET_INSUFFICIENT_FUNDS');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(100_000, $this->balance($this->alice));

        config(['wallet.pay_with_wallet_enabled' => false]);
        $this->checkout(['payment_method' => 'cash', 'wallet_centimes' => 50_000])->assertStatus(409)->assertJsonPath('error.code', 'WALLET_UNAVAILABLE');
        $this->assertSame(0, Order::query()->count());
    }

    // --- Finance -------------------------------------------------------------

    #[Test]
    public function finance_adjusts_with_a_reason_sees_the_wallet_and_the_money_held(): void
    {
        $finance = User::factory()->adminWith(AdminRole::Finance)->create();
        $this->forgetAuthenticatedUser();
        $this->flushHeaders();
        $key = (string) Str::uuid();

        $this->actingAs($finance)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/admin/wallet/customers/'.$this->alice->public_id.'/adjustments', ['amount_centimes' => 700_000, 'reason' => 'Refund for a lost order'])
            ->assertCreated()->assertJsonPath('data.balance_centimes', 700_000);
        // Resent: given once.
        $this->actingAs($finance)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/admin/wallet/customers/'.$this->alice->public_id.'/adjustments', ['amount_centimes' => 700_000, 'reason' => 'Refund for a lost order']);
        $this->assertSame(700_000, $this->balance($this->alice));
        $this->assertSame(1, AuditLog::query()->where('action', 'wallet.adjusted')->count());

        $this->actingAs($finance)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/wallet/customers/'.$this->alice->public_id.'/adjustments', ['amount_centimes' => -900_000, 'reason' => 'Taking too much'])
            ->assertStatus(409)->assertJsonPath('error.code', 'WALLET_INSUFFICIENT_FUNDS');

        $this->actingAs($finance)->getJson('/api/v1/admin/wallet/customers/'.$this->alice->public_id)->assertOk()
            ->assertJsonPath('data.balance_centimes', 700_000)
            ->assertJsonPath('data.entries.data.0.reason', 'Refund for a lost order');

        $this->actingAs($finance)->getJson('/api/v1/admin/wallet/report')->assertOk()
            ->assertJsonPath('data.held.0.customer_money_held_centimes', 700_000)
            ->assertJsonPath('data.ledger_problems', []);

        $support = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $this->forgetAuthenticatedUser();
        $this->flushHeaders();
        $this->actingAs($support)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/wallet/customers/'.$this->alice->public_id.'/adjustments', ['amount_centimes' => 100, 'reason' => 'Not allowed'])
            ->assertForbidden();
    }

    #[Test]
    public function the_settings_page_changes_switches_on_the_audit_trail_and_keeps_the_currency_while_money_is_held(): void
    {
        $finance = User::factory()->adminWith(AdminRole::Finance)->create();
        $this->forgetAuthenticatedUser();

        $this->actingAs($finance)->getJson('/api/v1/admin/wallet/settings')->assertOk()
            ->assertJsonPath('data.settings.transfers_enabled', true)
            ->assertJsonPath('data.money_held', false);

        $this->actingAs($finance)->putJson('/api/v1/admin/wallet/settings', ['transfers_enabled' => false, 'transfer' => ['max_centimes' => 5_000_000]])
            ->assertOk()->assertJsonPath('data.settings.transfers_enabled', false)->assertJsonPath('data.settings.transfer.max_centimes', 5_000_000);
        $this->assertTrue(AuditLog::query()->where('action', 'settings.wallet.changed')->exists());
        $this->send($this->alice, '0850000002', 100_000)->assertStatus(409)->assertJsonPath('error.code', 'WALLET_UNAVAILABLE');

        $this->fund($this->alice, 100_000);
        $this->forgetAuthenticatedUser();
        $this->flushHeaders();
        $this->actingAs($finance)->putJson('/api/v1/admin/wallet/settings', ['currency' => 'USD'])->assertStatus(422);
    }

    // --- Saved cards ---------------------------------------------------------

    #[Test]
    public function cards_are_hidden_without_a_provider_and_kept_only_as_provider_tokens(): void
    {
        $this->as($this->alice)->getJson('/api/v1/customer/wallet')->assertOk()->assertJsonPath('data.top_up_methods.card', false);
        $this->as($this->alice)->postJson('/api/v1/customer/wallet/cards/setup')->assertStatus(503);

        config(['wallet.card_gateway' => 'simulated']);
        $this->app->forgetInstance(CardGateway::class);
        /** @var SimulatedCardGateway $cards */
        $cards = app(CardGateway::class);

        $setup = $this->as($this->alice)->postJson('/api/v1/customer/wallet/cards/setup')->assertCreated()->json('data');
        $callback = $cards->setupCallback([
            'reference' => $setup['reference'], 'customer_id' => $this->alice->public_id, 'token' => 'tok_abc123',
            'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030,
        ]);

        // Unsigned: refused.
        $this->call('POST', '/api/v1/payments/card-webhooks/simulated_cards', [], [], [], ['CONTENT_TYPE' => 'application/json'], $callback['body'])->assertUnauthorized();
        $this->call('POST', '/api/v1/payments/card-webhooks/simulated_cards', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_TASTYLIFE_SIGNATURE' => $callback['headers']['x-tastylife-signature'],
        ], $callback['body'])->assertOk();

        $card = WalletCard::query()->firstOrFail();
        $this->assertNotSame('tok_abc123', DB::table('wallet_cards')->value('provider_token'), 'The token is encrypted at rest.');
        $this->assertSame('tok_abc123', $card->provider_token);
        $this->assertSame(['id', 'brand', 'last4', 'exp_month', 'exp_year', 'expired'], array_keys(WalletCards::present($card)));
        $this->assertSame(['id', 'public_id', 'customer_id', 'provider', 'provider_token', 'provider_token_hash', 'brand', 'last4', 'exp_month', 'exp_year', 'removed_at', 'created_at', 'updated_at'], Schema::getColumnListing('wallet_cards'), 'No column for a card number or security code.');

        $this->as($this->alice)->withHeader('Idempotency-Key', 'card-topup-1')->postJson('/api/v1/customer/wallet/top-ups', [
            'source' => 'card', 'card_id' => $card->public_id, 'amount_centimes' => 300_000,
        ])->assertCreated()->assertJsonPath('data.balance_centimes', 300_000);
        $this->assertSame(300_000, $this->balance($this->alice));

        $this->as($this->alice)->deleteJson('/api/v1/customer/wallet/cards/'.$card->public_id)->assertOk();
        $this->as($this->alice)->getJson('/api/v1/customer/wallet')->assertJsonPath('data.cards', []);
        $this->as($this->bob)->deleteJson('/api/v1/customer/wallet/cards/'.$card->public_id)->assertNotFound();
    }
}
