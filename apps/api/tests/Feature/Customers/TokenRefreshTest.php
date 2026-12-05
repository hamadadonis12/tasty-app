<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CustomerAuthService;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staying signed in (RM-41).
 *
 * Tokens end thirty days after they are issued. A customer who keeps using
 * the app swaps theirs for a new one every few days and is never signed out;
 * a phone left in a drawer for a month still is.
 */
final class TokenRefreshTest extends TestCase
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
            'first_name' => 'Grace',
            'last_name' => 'Mbuyi',
            'email' => 'grace@example.test',
            'phone' => '+243850000002',
        ]);
        $result = $auth->verifySignup('+243850000002', $begin['code'], 'customer-app:install-1', $begin['registration_id']);

        $this->customer = $result['customer'];
        $this->token = $result['token'];
    }

    private function refresh(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->postJson('/api/v1/customer/auth/refresh');
    }

    private function me(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/v1/customer/me');
    }

    #[Test]
    public function a_customer_gets_a_new_token_that_works(): void
    {
        $response = $this->refresh($this->token)->assertOk();

        $new = (string) $response->json('data.token');
        $this->assertNotSame('', $new);
        $this->assertNotSame($this->token, $new);
        $this->assertNotNull($response->json('data.expires_at'));

        $this->me($new)->assertOk()->assertJsonPath('data.customer.first_name', 'Grace');
    }

    #[Test]
    public function the_new_token_keeps_the_phones_name(): void
    {
        $this->refresh($this->token)->assertOk();

        // So the next sign-in on this phone still replaces it.
        $names = $this->customer->user->tokens()->pluck('name')->unique()->values()->all();
        $this->assertSame(['customer-app:install-1'], $names);
    }

    #[Test]
    public function the_old_token_works_a_few_minutes_more_then_stops(): void
    {
        $this->refresh($this->token)->assertOk();

        // A reply lost on the way back leaves the phone with a working token.
        $this->me($this->token)->assertOk();

        $this->travel(CustomerAuthService::REFRESH_GRACE_MINUTES + 1)->minutes();
        $this->me($this->token)->assertUnauthorized();
    }

    #[Test]
    public function a_customer_who_keeps_using_the_app_is_never_signed_out(): void
    {
        $this->travel(20)->days();
        $new = (string) $this->refresh($this->token)->assertOk()->json('data.token');

        // Forty days after signing in: past the first token's thirty.
        $this->travel(20)->days();
        $this->me($this->token)->assertUnauthorized();
        $this->me($new)->assertOk();
    }

    #[Test]
    public function an_unused_phone_is_still_signed_out_after_thirty_days(): void
    {
        $this->travel(31)->days();

        $this->refresh($this->token)->assertUnauthorized();
    }

    #[Test]
    public function a_guest_cannot_refresh(): void
    {
        $this->postJson('/api/v1/customer/auth/refresh')->assertUnauthorized();
    }

    #[Test]
    public function a_signed_out_token_cannot_be_refreshed(): void
    {
        $this->withToken($this->token)->postJson('/api/v1/customer/logout')->assertNoContent();

        $this->refresh($this->token)->assertUnauthorized();
    }
}
