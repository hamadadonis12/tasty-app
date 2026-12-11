<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CustomerAuthService;
use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeviceToken;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A customer deleting their own account.
 */
final class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);

        $auth = app(CustomerAuthService::class);
        $begin = $auth->beginSignup([
            'first_name' => 'Jérôme',
            'last_name' => 'Kalala',
            'email' => 'jerome@example.test',
            'phone' => '+243850000001',
            'address' => ['label' => 'Home', 'address' => 'Avenue Kasa-Vubu 45', 'lat' => -4.33, 'lng' => 15.29],
        ]);
        $result = $auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        $this->customer = $result['customer'];
        $this->token = $result['token'];
    }

    /** Asks for the code first, as the app does (audit NF-018). */
    private function deleteAccount(?array $body = null)
    {
        if ($body === null) {
            $code = $this->withToken($this->token)->postJson('/api/v1/customer/account/deletion-code')
                ->assertStatus(202)->json('data.code');
            $this->app['auth']->forgetGuards();
            $body = ['confirm' => true, 'code' => $code];
        }

        return $this->withToken($this->token)->deleteJson('/api/v1/customer/account', $body);
    }

    private function order(OrderStatus $status): Order
    {
        return Order::factory()->create([
            'customer_id' => $this->customer->id,
            'branch_id' => Branch::factory()->create()->id,
            'customer_address_id' => $this->customer->addresses()->first()->id,
            'status' => $status,
        ]);
    }

    #[Test]
    public function accepting_the_terms_at_sign_up_is_recorded(): void
    {
        // Audit G-116.
        $auth = app(CustomerAuthService::class);
        $begin = $auth->beginSignup([
            'first_name' => 'Nadia', 'last_name' => 'Mbuyi', 'email' => 'nadia@example.test',
            'phone' => '+243850000099', 'terms_version' => '2026-12',
        ]);
        $result = $auth->verifySignup('+243850000099', $begin['code'], 'customer-app', $begin['registration_id']);

        $customer = $result['customer']->fresh();
        $this->assertSame('2026-12', $customer->terms_version);
        $this->assertNotNull($customer->terms_accepted_at);
    }

    #[Test]
    public function a_customer_can_download_everything_held_about_them(): void
    {
        // Audit G-128.
        $this->order(OrderStatus::Delivered);

        $export = $this->withToken($this->token)->getJson('/api/v1/customer/account/export')
            ->assertOk()
            ->assertJsonStructure(['data' => ['exported_at', 'profile', 'addresses', 'orders', 'loyalty']]);

        $this->assertSame('Avenue Kasa-Vubu 45', $export->json('data.addresses.0.address'));
        $this->assertCount(1, $export->json('data.orders'));
        $this->assertTrue(AuditLog::where('action', 'customer.data_exported')->exists());
    }

    #[Test]
    public function a_token_alone_cannot_delete_the_account(): void
    {
        // Audit NF-018: an unlocked phone or a leaked token is not enough.
        $this->deleteAccount(['confirm' => true])->assertStatus(422);
        $this->deleteAccount(['confirm' => true, 'code' => '000000'])->assertStatus(422);

        $this->assertNotNull($this->customer->fresh());
    }

    #[Test]
    public function it_needs_an_explicit_confirmation(): void
    {
        $this->deleteAccount([])->assertStatus(422);

        $this->assertSame('Jérôme', $this->customer->fresh()->first_name);
    }

    #[Test]
    public function everything_that_identifies_the_customer_is_gone(): void
    {
        DeviceToken::create(['user_id' => $this->customer->user_id, 'token' => 'phone', 'platform' => 'ios', 'app' => 'customer', 'last_seen_at' => now()]);
        $this->customer->forceFill(['dietary_preferences' => ['halal'], 'avoid_allergens' => ['peanuts']])->save();

        $this->deleteAccount()->assertNoContent();

        $customer = $this->customer->fresh();
        $this->assertSame([], $customer->getAttribute('dietary_preferences'));
        $this->assertSame([], $customer->getAttribute('avoid_allergens'));
        $this->assertSame('Deleted customer', $customer->name);
        $this->assertNull($customer->first_name);
        $this->assertNull($customer->email);
        $this->assertNull($customer->phone);
        $this->assertSame(0, CustomerAddress::where('customer_id', $customer->id)->count());
        $this->assertSame(0, DeviceToken::count());

        $user = $customer->user;
        $this->assertNull($user->phone);
        $this->assertStringEndsWith('@deleted.invalid', $user->email);
        $this->assertTrue($user->isSuspended());
        $this->assertSame(0, $user->tokens()->count());
    }

    #[Test]
    public function the_session_stops_working_at_once(): void
    {
        $this->deleteAccount()->assertNoContent();

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token)->getJson('/api/v1/customer/me')->assertUnauthorized();
    }

    #[Test]
    public function past_orders_stay_for_the_restaurants_records_without_saying_whose_they_were(): void
    {
        $order = $this->order(OrderStatus::Delivered);
        $order->forceFill(['address_snapshot' => [
            'address' => 'Avenue Kasa-Vubu 45', 'commune' => 'Kasa-Vubu', 'landmark' => 'Blue gate',
            'instructions' => 'Call when outside', 'lat' => -4.33, 'lng' => 15.29,
        ]])->save();

        $this->deleteAccount()->assertNoContent();

        $order->refresh();
        $this->assertSame($this->customer->id, $order->customer_id);
        $this->assertNull($order->customer_address_id);
        $this->assertSame('Deleted customer', $order->customer->name);

        // Audit NF-048: the order no longer says where they live.
        $this->assertSame(['commune' => 'Kasa-Vubu'], $order->address_snapshot);
    }

    #[Test]
    public function an_order_on_its_way_must_arrive_first(): void
    {
        $this->order(OrderStatus::Preparing);

        $this->withHeader('Accept-Language', 'fr');
        $this->deleteAccount()
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ORDER_ALREADY_ACTIVE')
            ->assertJsonPath('error.message', 'Votre compte pourra être supprimé une fois votre commande en cours livrée ou annulée.');

        $this->assertSame('Jérôme', $this->customer->fresh()->first_name);
    }

    #[Test]
    public function the_number_can_open_a_new_account_straight_away(): void
    {
        $this->deleteAccount()->assertNoContent();

        $auth = app(CustomerAuthService::class);
        $begin = $auth->beginSignup([
            'first_name' => 'Nouveau', 'last_name' => 'Client', 'email' => 'jerome@example.test', 'phone' => '+243850000001',
        ]);
        $result = $auth->verifySignup('+243850000001', $begin['code'], 'customer-app', $begin['registration_id']);

        $this->assertNotSame($this->customer->id, $result['customer']->id);
        $this->assertSame('Nouveau', $result['customer']->first_name);
    }

    #[Test]
    public function the_audit_trail_records_the_deletion_but_not_the_data(): void
    {
        $this->deleteAccount()->assertNoContent();

        $entry = AuditLog::where('action', 'customer.account_deleted')->sole();
        $this->assertStringNotContainsString('850000001', json_encode($entry->toArray()));
        $this->assertStringNotContainsString('Jérôme', json_encode($entry->toArray()));
    }
}
