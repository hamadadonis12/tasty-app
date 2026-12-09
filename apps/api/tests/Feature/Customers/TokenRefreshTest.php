<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CustomerAuthService;
use App\Models\AuditLog;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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

    #[Test]
    public function refreshing_a_swapped_token_after_its_successor_was_used_ends_the_devices_sign_ins(): void
    {
        // Review L9: the old token could be refreshed again and again, each
        // time making another independent 30-day token.
        $new = (string) $this->refresh($this->token)->assertOk()->json('data.token');
        $this->me($new)->assertOk(); // the real phone carries on with it

        // Someone holding the old token tries to swap it too, later.
        $this->travel(CustomerAuthService::RETRY_WINDOW_SECONDS + 1)->seconds();
        $this->refresh($this->token)->assertUnauthorized();

        $this->me($new)->assertUnauthorized();
        $this->me($this->token)->assertUnauthorized();
        $this->assertSame(0, $this->customer->user->tokens()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.token_reuse_detected']);
    }

    #[Test]
    public function two_refreshes_at_once_never_sign_the_customer_out(): void
    {
        // PR #53 review, finding 4: the second refresh deleted the first
        // one's token, and a request already made with it looked like theft.
        $first = (string) $this->refresh($this->token)->assertOk()->json('data.token');
        $this->me($first)->assertOk(); // used before the second reply arrives
        $second = (string) $this->refresh($this->token)->assertOk()->json('data.token');

        // Whichever reply the app keeps works: it is the same one.
        $this->assertSame($first, $second);
        $this->me($first)->assertOk();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'customer.token_reuse_detected']);
    }

    #[Test]
    public function repeats_within_the_window_mint_nothing_and_are_recorded(): void
    {
        // PR #60 review, finding 4: every repeat inside the window issued
        // another 30-day token, as many as the old token's holder asked for.
        $first = (string) $this->refresh($this->token)->assertOk()->json('data.token');

        foreach (range(1, 5) as $_) {
            $this->assertSame($first, (string) $this->refresh($this->token)->assertOk()->json('data.token'));
        }

        // The old token, in its grace minutes, and its one successor.
        $this->assertSame(2, $this->customer->user->tokens()->count());
        $this->assertSame(5, AuditLog::where('action', 'customer.token_refresh_repeated')->count());
    }

    #[Test]
    public function replays_never_push_out_the_customers_other_phones(): void
    {
        // Nine other phones: ten sign-ins, the most a customer holds.
        $auth = app(CustomerAuthService::class);
        foreach (range(2, 10) as $n) {
            $this->travel(2)->minutes();
            $code = $auth->requestLoginCode('+243850000002')['code'];
            $auth->verifyLoginCode('+243850000002', $code, "customer-app:install-{$n}");
        }
        $others = $this->customer->user->tokens()->where('name', '!=', 'customer-app:install-1')->pluck('id')->all();
        $this->assertCount(9, $others);

        $this->refresh($this->token)->assertOk();
        foreach (range(1, 5) as $_) {
            $this->refresh($this->token)->assertOk();
        }
        // A real swap later on does not either.
        $this->travel(CustomerAuthService::RETRY_WINDOW_SECONDS + 1)->seconds();
        $this->refresh($this->token)->assertOk();

        $this->assertSame(9, $this->customer->user->tokens()->whereKey($others)->count());
    }

    #[Test]
    public function a_successor_signed_out_meanwhile_is_not_brought_back(): void
    {
        $new = (string) $this->refresh($this->token)->assertOk()->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->withToken($new)->postJson('/api/v1/customer/logout')->assertNoContent();

        $this->refresh($this->token)->assertUnauthorized();
    }

    #[Test]
    public function without_its_kept_copy_a_repeat_gets_one_more_successor_at_most(): void
    {
        // The copy lives in the cache, which a restart can empty.
        $first = (string) $this->refresh($this->token)->assertOk()->json('data.token');
        Cache::flush();

        $second = (string) $this->refresh($this->token)->assertOk()->json('data.token');
        $this->assertNotSame($first, $second);
        Cache::flush();

        $this->refresh($this->token)->assertUnauthorized();

        // Refused, not ended: both replies still work.
        $this->me($first)->assertOk();
        $this->me($second)->assertOk();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'customer.token_reuse_detected']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.token_refresh_repeated', 'reason' => 'refresh_token_refused']);
    }

    #[Test]
    public function a_lost_reply_can_be_retried_later_without_forking_the_sign_in(): void
    {
        // The reply carrying the first new token never arrived; the app
        // tries again a few minutes later, still inside the old token's grace.
        $lost = (string) $this->refresh($this->token)->assertOk()->json('data.token');
        $this->travel(2)->minutes();
        $retried = (string) $this->refresh($this->token)->assertOk()->json('data.token');

        $this->me($retried)->assertOk();
        $this->me($lost)->assertUnauthorized();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'customer.token_reuse_detected']);
    }

    #[Test]
    public function a_customer_holds_at_most_ten_sign_ins(): void
    {
        $auth = app(CustomerAuthService::class);

        foreach (range(1, 12) as $n) {
            $this->travel(2)->minutes();
            $code = $auth->requestLoginCode('+243850000002')['code'];
            $auth->verifyLoginCode('+243850000002', $code, "customer-app:install-{$n}0");
        }

        $this->assertSame(CustomerAuthService::LIVE_TOKENS_PER_CUSTOMER, $this->customer->user->tokens()->count());
        // The oldest went first.
        $this->assertSame(0, $this->customer->user->tokens()->where('name', 'customer-app:install-1')->count());
    }
}
