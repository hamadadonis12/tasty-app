<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Providers\AppServiceProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Browser origins and cookie-session hosts on a live server (audit NF-078).
 */
final class ProductionOriginsTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }

        parent::tearDown();
    }

    #[Test]
    public function a_live_server_derives_both_lists_from_the_portal_addresses(): void
    {
        $this->env([
            'APP_ENV' => 'production',
            'OWNER_PORTAL_URL' => 'https://restaurant.example.cd',
            'ADMIN_PORTAL_URL' => 'https://admin.example.cd/',
            'CORS_ALLOWED_ORIGINS' => null,
            'SANCTUM_STATEFUL_DOMAINS' => null,
        ]);

        $cors = require base_path('config/cors.php');
        $sanctum = require base_path('config/sanctum.php');

        $this->assertSame(['https://restaurant.example.cd', 'https://admin.example.cd'], $cors['allowed_origins']);
        $this->assertSame(['restaurant.example.cd', 'admin.example.cd'], $sanctum['stateful']);
    }

    #[Test]
    public function a_laptop_also_accepts_localhost(): void
    {
        $this->env(['APP_ENV' => 'local', 'OWNER_PORTAL_URL' => null, 'ADMIN_PORTAL_URL' => null,
            'CORS_ALLOWED_ORIGINS' => null, 'SANCTUM_STATEFUL_DOMAINS' => null]);

        $cors = require base_path('config/cors.php');
        $sanctum = require base_path('config/sanctum.php');

        $this->assertContains('http://localhost:3001', $cors['allowed_origins']);
        $this->assertContains('http://127.0.0.1:3002', $cors['allowed_origins']);
        $this->assertContains('localhost:3001', $sanctum['stateful']);
    }

    #[Test]
    public function a_live_server_pointing_at_localhost_refuses_to_start(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config([
            'cors.allowed_origins' => ['https://admin.example.cd', 'http://localhost:3002'],
            'sanctum.stateful' => ['admin.example.cd'],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cors.allowed_origins');

        $this->guard();
    }

    #[Test]
    public function a_live_server_with_real_addresses_starts(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config([
            'cors.allowed_origins' => ['https://admin.example.cd'],
            'sanctum.stateful' => ['admin.example.cd', 'restaurant.example.cd'],
        ]);

        $this->guard();
        $this->addToAssertionCount(1);
    }

    private function guard(): void
    {
        $method = new \ReflectionMethod(AppServiceProvider::class, 'refuseLocalOriginsInProduction');
        $method->invoke(new AppServiceProvider($this->app));
    }

    /** @param  array<string, string|null>  $values */
    private function env(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->saved[$key] ??= $_ENV[$key] ?? null;

            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
    }
}
