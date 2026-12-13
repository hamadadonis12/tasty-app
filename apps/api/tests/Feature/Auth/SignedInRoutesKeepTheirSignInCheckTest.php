<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\Accounts\AdminRole;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every route for a signed-in person really checks the sign-in (security
 * review, 13 Dec 2026).
 *
 * Several route files wrote Route::middleware([auth, active])->...->middleware([admin
 * checks]). Laravel keeps only the last middleware() of such a chain, so the
 * token check and the stopped-account check were silently dropped from the
 * Team page, network access, zones, the status page, "Show number", app
 * settings, the emails log, resend invitation and deleting a fee rule. With
 * a real token those pages answered 403 to every administrator, and a
 * stopped account was never refused there.
 */
final class SignedInRoutesKeepTheirSignInCheckTest extends TestCase
{
    use RefreshDatabase;

    /** Public on purpose: sign-in, browsing, signed links, keys of their own. */
    private const PUBLIC_PREFIXES = [
        'api/v1/admin-gate/',
        'api/v1/admin/status-alerts', // Alertmanager, by its own secret
    ];

    #[Test]
    public function every_admin_owner_and_driver_route_requires_a_token_and_an_active_account(): void
    {
        $missing = [];

        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();

            if (! preg_match('#^api/v1/(admin|owner|driver)/#', $uri)) {
                continue;
            }
            foreach (self::PUBLIC_PREFIXES as $public) {
                if (str_starts_with($uri, $public)) {
                    continue 2;
                }
            }
            // A driver applying or resetting a password is not signed in yet.
            if (preg_match('#^api/v1/driver/(signup|password)#', $uri)) {
                continue;
            }

            $middleware = app('router')->gatherRouteMiddleware($route);
            $hasAuth = (bool) array_filter($middleware, fn ($m): bool => is_string($m) && str_starts_with($m, Authenticate::class.':sanctum'));
            $hasActive = in_array(EnsureAccountIsActive::class, $middleware, true);

            if (! $hasAuth || ! $hasActive) {
                $missing[] = implode('|', $route->methods()).' '.$uri;
            }
        }

        $this->assertSame([], $missing, 'These routes do not check the token or the stopped account.');
    }

    #[Test]
    public function an_administrator_with_a_real_token_can_open_the_new_console_pages(): void
    {
        $this->seedRoles();
        $admin = User::factory()->adminWith(AdminRole::SuperAdmin)->create();
        $token = $admin->createToken('admin-console:test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/emails')->assertOk();
        $this->withToken($token)->getJson('/api/v1/admin/team')->assertOk();
        $this->withToken($token)->getJson('/api/v1/admin/zones')->assertOk();
        $this->withToken($token)->getJson('/api/v1/admin/status-page')->assertOk();
    }

    #[Test]
    public function without_a_token_or_with_a_stopped_account_they_answer_sign_in_first(): void
    {
        $this->seedRoles();
        $this->getJson('/api/v1/admin/emails')->assertUnauthorized();
        $this->getJson('/api/v1/admin/network')->assertUnauthorized();

        $admin = User::factory()->adminWith(AdminRole::SuperAdmin)->create();
        $token = $admin->createToken('admin-console:test')->plainTextToken;
        $admin->suspend('Left the company');
        $this->forgetAuthenticatedUser();

        $this->withToken($token)->getJson('/api/v1/admin/team')->assertStatus(401);
    }
}
