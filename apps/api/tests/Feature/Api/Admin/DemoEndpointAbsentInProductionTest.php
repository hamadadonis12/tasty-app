<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * In production the demo endpoint does not exist.
 *
 * Not "exists and refuses". A 403 confirms to whoever is probing that the
 * endpoint is there and that they simply lack the permission, which is a
 * useful thing to learn about an endpoint that hands out customer handover
 * codes. A route that was never registered cannot be found at all.
 *
 * This test boots a second application in the production environment, because
 * the guarantee is about route registration rather than about a check inside a
 * controller - and a test that called the controller directly would pass even
 * if the route were registered everywhere.
 */
final class DemoEndpointAbsentInProductionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Boot the application as production.
     *
     * APP_ENV is set in the process environment before the framework starts,
     * because Laravel's dotenv loader does not override variables that are
     * already set - so this wins over both .env and phpunit.xml.
     *
     * The infrastructure variables have to be pinned alongside it. PHPUnit's
     * <env> entries are what normally point the suite at tastylife_test, and
     * once APP_ENV changes the app happily reads the rest of .env instead -
     * which names the *development* database. A test that runs RefreshDatabase
     * against that wipes the developer's seeded demo data, and it does it
     * quietly. Pinning them keeps "run as production" a statement about the
     * environment name and nothing else.
     */
    /** @var array<string, string|false> what each pinned variable was before */
    private array $before = [];

    public function createApplication(): Application
    {
        // The database the suite was started with (phpunit.xml, or a
        // DB_DATABASE given for a parallel run), never a fixed name.
        $database = getenv('DB_DATABASE') ?: 'tastylife_test';

        foreach ([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => $database,
            'DB_TIMEZONE' => 'UTC',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'BCRYPT_ROUNDS' => '4',
            // A production server refuses to start with localhost origins
            // (audit NF-078), so it is given real-looking portal addresses.
            'OWNER_PORTAL_URL' => 'https://restaurant.example.test',
            'ADMIN_PORTAL_URL' => 'https://admin.example.test',
            // Pinned too, so a developer's .env with localhost cannot leak in.
            'CORS_ALLOWED_ORIGINS' => 'https://restaurant.example.test,https://admin.example.test',
            'SANCTUM_STATEFUL_DOMAINS' => 'restaurant.example.test,admin.example.test',
            // And it refuses to start with sign-in codes shown (QA TL-059),
            // which a developer's .env turns on.
            'OTP_EXPOSE_IN_RESPONSES' => 'false',
            'OTP_DEMO_ACCEPT_ANY_CODE' => 'false',
        ] as $key => $value) {
            $this->before[$key] ??= getenv($key);
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        // A fresh reader of the environment: the shared one lets .env
        // overwrite any value an earlier test's application loaded from it,
        // so the pins above lost to .env whenever this ran after another test.
        Env::enablePutenv();

        $app = require __DIR__.'/../../../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Hand the process back as it was found, so the rest of the suite is
        // not silently running as production - or against another database.
        foreach ($this->before as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }

    #[Test]
    public function the_application_really_is_running_as_production(): void
    {
        // Without this the rest of the class would pass vacuously.
        $this->assertSame('production', app()->environment());

        // And against the test database, not the developer's.
        $this->assertSame(getenv('DB_DATABASE') ?: 'tastylife_test', config('database.connections.pgsql.database'));
    }

    #[Test]
    public function the_demo_route_is_not_registered_at_all(): void
    {
        $this->assertFalse(
            Route::has('api.admin.demo.handover-code'),
            'The demo handover-code route is registered in production.',
        );

        $demoRoutes = collect(Route::getRoutes())
            ->filter(fn ($route): bool => str_contains($route->uri(), 'demo'))
            ->map(fn ($route): string => $route->uri())
            ->values();

        $this->assertEmpty($demoRoutes, 'Demo routes present in production: '.$demoRoutes->implode(', '));
    }

    #[Test]
    public function requesting_it_as_an_administrator_returns_not_found(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();

        // An administrator with every permission, so the 404 is about the
        // route not existing rather than about authorization.
        $response = $this->actingAs($admin)->getJson(
            '/api/v1/admin/demo/handover-code/00000000-0000-0000-0000-000000000000'
        );

        $response->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');

        // And nothing in the body hints that a demo affordance exists.
        $this->assertStringNotContainsString('demo', strtolower($response->getContent()));
        $this->assertStringNotContainsString('handover', strtolower($response->getContent()));
    }

    #[Test]
    public function turning_the_flag_on_in_production_does_not_bring_it_back(): void
    {
        config(['demo.endpoints_enabled' => true]);

        // The environment check is first, so a misconfigured production
        // deployment cannot enable it by setting one variable.
        $this->assertFalse(Route::has('api.admin.demo.handover-code'));

        $this->seedRoles();

        $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/v1/admin/demo/handover-code/00000000-0000-0000-0000-000000000000')
            ->assertStatus(404);
    }
}
