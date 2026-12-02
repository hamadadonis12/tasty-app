<?php

declare(strict_types=1);

namespace Tests\Feature\Handover;

use App\Application\Customers\CustomerAuthService;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\HandoverCode;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The code the customer reads out at the door.
 *
 * One endpoint returns it in plaintext and only to the customer whose order it
 * is. The device doing the verifying - the driver's - must never hold the
 * answer, because that was precisely the weakness of the hard-coded PIN this
 * replaced.
 */
final class CustomerHandoverCodeTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private Delivery $delivery;

    private string $token;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);

        [$this->customer, $this->token] = $this->register();

        $branch = Branch::factory()->create();

        $this->order = Order::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $this->customer->id,
            'customer_address_id' => $this->customer->addresses()->first()->id,
            'status' => 'picked_up',
        ]);

        $this->delivery = Delivery::create([
            'order_id' => $this->order->id,
            'driver_id' => Driver::factory()->readyInGombe()->create()->id,
            'stage' => 'toCustomer',
            'branch_h3' => $branch->h3_cell,
            'customer_h3' => $this->customer->addresses()->first()->h3_cell,
            'payout_centimes' => 250000,
        ]);
    }

    /** @return array{0: Customer, 1: string} */
    private function register(string $phone = '+243850000001', string $email = 'a@example.test'): array
    {
        $auth = app(CustomerAuthService::class);

        $begin = $auth->beginSignup([
            'first_name' => 'Jérôme',
            'last_name' => 'Kalala',
            'email' => $email,
            'phone' => $phone,
            'address' => [
                'label' => 'Home',
                'address' => 'Avenue Kasa-Vubu 45',
                'lat' => -4.3167,
                'lng' => 15.3000,
            ],
        ]);

        $result = $auth->verifySignup($phone, $begin['code'], 'customer-app', $begin['registration_id']);

        return [$result['customer'], $result['token']];
    }

    private function headers(?string $token = null): array
    {
        $this->forgetAuthenticatedUser();

        return ['Authorization' => 'Bearer '.($token ?? $this->token)];
    }

    private function issue(?string $token = null, ?string $order = null)
    {
        return $this->postJson(
            '/api/v1/customer/orders/'.($order ?? $this->order->public_id).'/handover-code',
            [],
            $this->headers($token),
        );
    }

    // --- Issuing ------------------------------------------------------------

    #[Test]
    public function the_customer_whose_order_it_is_receives_a_code(): void
    {
        $response = $this->issue()->assertCreated();

        $code = $response->json('data.code');

        $this->assertMatchesRegularExpression('/^\d{4,8}$/', (string) $code);
        $this->assertNotNull($response->json('data.expires_at'));

        // Only the hash was kept, and it is the hash of what we were given.
        $record = HandoverCode::sole();
        $this->assertTrue(Hash::check((string) $code, $record->code_hash));
        $this->assertSame('argon2id', $record->algo);
    }

    #[Test]
    public function asking_again_rotates_the_code_and_kills_the_previous_one(): void
    {
        $first = $this->issue()->json('data.code');
        $second = $this->issue()->json('data.code');

        $this->assertNotSame($first, $second, 'The code did not rotate.');

        $record = HandoverCode::sole();

        // The old one no longer opens the door. A code read aloud in the wrong
        // doorway stops working the moment the customer asks for another.
        $this->assertFalse(Hash::check((string) $first, $record->code_hash));
        $this->assertTrue(Hash::check((string) $second, $record->code_hash));
        $this->assertSame(1, HandoverCode::count());
    }

    #[Test]
    public function a_rotation_keeps_the_attempt_counter_and_any_lock(): void
    {
        $this->issue();

        HandoverCode::sole()->forceFill(['failed_attempts' => 3, 'locked_at' => now()])->save();

        $this->issue()->assertCreated();

        // Resetting here let a driver guess, ask for a new code, and guess
        // again without end (audit G-149). Only an administrator lifts a lock.
        $this->assertSame(3, HandoverCode::sole()->failed_attempts);
        $this->assertNotNull(HandoverCode::sole()->locked_at);
    }

    #[Test]
    public function the_driver_can_verify_the_code_the_customer_was_given(): void
    {
        // Verification is only accepted once the driver is at the door.
        $this->delivery->forceFill(['stage' => 'arrived'])->save();

        $code = $this->issue()->json('data.code');

        $driver = $this->delivery->driver;
        $driverToken = $driver->user->createToken('driver-app')->plainTextToken;

        $this->forgetAuthenticatedUser();

        // The round trip the whole design exists for: the customer reads out
        // digits the driver's device never held.
        $this->postJson(
            "/api/v1/driver/delivery/{$this->delivery->public_id}/handover",
            ['code' => $code],
            ['Authorization' => 'Bearer '.$driverToken],
        )->assertOk();
    }

    // --- Who may ask --------------------------------------------------------

    #[Test]
    public function another_customers_order_answers_exactly_as_an_invented_one(): void
    {
        [, $otherToken] = $this->register('+243850000002', 'b@example.test');

        $theirs = $this->issue($otherToken)->assertStatus(404);
        $invented = $this->issue($otherToken, (string) Str::uuid())->assertStatus(404);

        // An endpoint that hands out credentials must not also confirm which
        // order references exist.
        $this->assertSame($invented->json('error.code'), $theirs->json('error.code'));
        $this->assertSame($invented->json('error.message'), $theirs->json('error.message'));
        $this->assertSame(0, HandoverCode::count());
    }

    #[Test]
    public function a_guest_gets_nothing(): void
    {
        $this->postJson('/api/v1/customer/orders/'.$this->order->public_id.'/handover-code')
            ->assertStatus(401);

        $this->assertSame(0, HandoverCode::count());
    }

    #[Test]
    public function the_driver_assigned_to_the_delivery_cannot_ask_for_the_code(): void
    {
        $driver = $this->delivery->driver;
        $token = $driver->user->createToken('driver-app')->plainTextToken;

        // The device that verifies must not be able to fetch the answer.
        $this->issue($token)->assertStatus(403);

        $this->assertSame(0, HandoverCode::count());
    }

    // --- When it may be asked for -------------------------------------------

    #[Test]
    public function no_code_exists_before_a_driver_has_the_order(): void
    {
        $this->delivery->forceFill(['stage' => 'toRestaurant'])->save();

        $response = $this->issue()->assertStatus(409);

        $this->assertSame('no_delivery_yet', $response->json('error.details.hint'));
        // An honest waiting state, not a credential issued an hour early.
        $this->assertSame(0, HandoverCode::count());
    }

    #[Test]
    public function an_order_with_no_delivery_at_all_says_so(): void
    {
        $this->delivery->forceFill(['stage' => 'cancelled', 'cancelled_at' => now()])->save();

        $this->issue()->assertStatus(409);
        $this->assertSame(0, HandoverCode::count());
    }

    #[Test]
    public function the_app_can_ask_whether_a_code_is_available_without_minting_one(): void
    {
        $this->delivery->forceFill(['stage' => 'toRestaurant'])->save();

        $waiting = $this->getJson(
            '/api/v1/customer/orders/'.$this->order->public_id.'/handover-code',
            $this->headers(),
        )->assertOk();

        $this->assertFalse($waiting->json('data.available'));
        $this->assertNotNull($waiting->json('data.reason'));
        // Checking is not issuing.
        $this->assertSame(0, HandoverCode::count());

        $this->delivery->forceFill(['stage' => 'arrived'])->save();

        $ready = $this->getJson(
            '/api/v1/customer/orders/'.$this->order->public_id.'/handover-code',
            $this->headers(),
        )->assertOk();

        $this->assertTrue($ready->json('data.available'));
        $this->assertSame(0, HandoverCode::count());
    }

    // --- What must never carry it --------------------------------------------

    #[Test]
    public function the_code_never_appears_anywhere_else(): void
    {
        $code = (string) $this->issue()->json('data.code');

        $surfaces = [
            'tracking' => $this->getJson(
                '/api/v1/customer/orders/'.$this->order->public_id.'/tracking',
                $this->headers(),
            ),
            'order' => $this->getJson(
                '/api/v1/customer/orders/'.$this->order->public_id,
                $this->headers(),
            ),
            'availability' => $this->getJson(
                '/api/v1/customer/orders/'.$this->order->public_id.'/handover-code',
                $this->headers(),
            ),
        ];

        foreach ($surfaces as $name => $response) {
            $this->assertStringNotContainsString(
                $code,
                $response->getContent(),
                "The handover code leaked into the {$name} response.",
            );
            $this->assertStringNotContainsStringIgnoringCase(
                'code_hash',
                $response->getContent(),
                "The {$name} response exposes the stored hash.",
            );
        }

        // Nor into the driver's own view of the delivery.
        $driverToken = $this->delivery->driver->user->createToken('d')->plainTextToken;
        $this->forgetAuthenticatedUser();

        $driverView = $this->getJson(
            '/api/v1/driver/delivery/current',
            ['Authorization' => 'Bearer '.$driverToken],
        );

        $this->assertStringNotContainsString($code, $driverView->getContent());
    }

    #[Test]
    public function the_audit_trail_records_the_request_but_not_the_digits(): void
    {
        $code = (string) $this->issue()->json('data.code');

        $entry = AuditLog::where('action', 'customer.handover_code.issued')->sole();

        $this->assertSame($this->customer->user_id, $entry->actor_id);

        // That somebody asked, and when, is worth keeping. The code is a
        // credential: writing it here would put it in the one table built to
        // be read later.
        $this->assertStringNotContainsString($code, json_encode($entry->toArray()));
    }

    #[Test]
    public function rotation_is_rate_limited(): void
    {
        // Each call invalidates the last, so without a limit a loop could keep
        // a delivery from ever completing.
        for ($i = 0; $i < 5; $i++) {
            $this->issue()->assertCreated();
        }

        $this->issue()->assertStatus(429);
    }
}
