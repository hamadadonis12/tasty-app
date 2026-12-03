<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Application\Accounts\PasswordSetup;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Sign-in tokens come from the cache, and revoked means revoked at once
 * (audit G-90).
 */
final class TokenCacheTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $this->user = User::factory()->admin()->create(['email' => 'cache-test@tastylife.cd']);
        $this->token = $this->user->createToken('phone')->plainTextToken;
    }

    private function me(?string $token = null)
    {
        $this->forgetAuthenticatedUser();

        return $this->withToken($token ?? $this->token)->getJson('/api/v1/auth/me');
    }

    private function mine(): PersonalAccessToken
    {
        return PersonalAccessToken::query()->findOrFail((int) explode('|', $this->token, 2)[0]);
    }

    /** @return list<string> the token-table statements a request ran */
    private function tokenQueries(callable $request): array
    {
        $seen = [];
        DB::listen(function ($query) use (&$seen): void {
            if (str_contains($query->sql, 'personal_access_tokens')) {
                $seen[] = $query->sql;
            }
        });

        $request();

        return $seen;
    }

    #[Test]
    public function after_the_first_request_the_token_is_not_read_or_written_again(): void
    {
        $this->me()->assertOk();

        $queries = $this->tokenQueries(fn () => $this->me()->assertOk()->assertJsonPath('data.user.id', $this->user->public_id));

        $this->assertSame([], $queries);
    }

    #[Test]
    public function the_secret_is_still_checked_on_every_request(): void
    {
        $this->me()->assertOk();

        [$id] = explode('|', $this->token, 2);
        $this->me($id.'|not-the-secret')->assertUnauthorized();
        $this->me('999999|whatever')->assertUnauthorized();
    }

    #[Test]
    public function signing_out_ends_the_token_at_once(): void
    {
        $this->me()->assertOk();

        $this->forgetAuthenticatedUser();
        $this->withToken($this->token)->postJson('/api/v1/auth/logout')->assertSuccessful();

        $this->me()->assertUnauthorized();
    }

    #[Test]
    public function a_suspension_ends_every_token_at_once(): void
    {
        $other = $this->user->createToken('laptop')->plainTextToken;
        $this->me()->assertOk();
        $this->me($other)->assertOk();

        $this->user->suspend('Fraud check');

        $this->me()->assertUnauthorized();
        $this->me($other)->assertUnauthorized();
    }

    #[Test]
    public function signing_out_everywhere_ends_every_token_at_once(): void
    {
        $this->me()->assertOk();

        DB::transaction(fn () => $this->user->tokens()->delete());

        $this->me()->assertUnauthorized();
    }

    #[Test]
    public function a_password_change_ends_every_token_at_once(): void
    {
        $this->me()->assertOk();

        /** @var PasswordBroker $broker */
        $broker = Password::broker('users');
        $reset = $broker->createToken($this->user);
        app(PasswordSetup::class)->complete('cache-test@tastylife.cd', $reset, 'a-new-password-2026');

        $this->me()->assertUnauthorized();
    }

    #[Test]
    public function revoking_one_token_leaves_the_others(): void
    {
        $other = $this->user->createToken('laptop')->plainTextToken;
        $this->me()->assertOk();
        $this->me($other)->assertOk();

        $this->user->tokens()->where('name', 'phone')->delete();

        $this->me()->assertUnauthorized();
        $this->me($other)->assertOk();
    }

    #[Test]
    public function last_used_at_is_written_at_most_once_a_minute(): void
    {
        $this->me()->assertOk();
        $first = $this->mine()->getAttribute('last_used_at');
        $this->assertNotNull($first);

        $this->travel(20)->seconds();
        $this->me()->assertOk();
        $this->assertEquals($first, $this->mine()->getAttribute('last_used_at'));

        $this->travel(2)->minutes();
        $this->me()->assertOk();
        $this->assertTrue($this->mine()->getAttribute('last_used_at')->gt($first));
    }

    #[Test]
    public function with_caching_off_every_request_reads_the_database(): void
    {
        config(['sanctum.token_cache_seconds' => 0]);
        $this->me()->assertOk();

        $this->assertNotSame([], $this->tokenQueries(fn () => $this->me()->assertOk()));
    }
}
