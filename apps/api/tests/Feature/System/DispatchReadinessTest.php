<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;
use App\Domain\Providers\H3Index;
use App\Infrastructure\Dispatch\UnavailableH3Index;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class DispatchReadinessTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_readiness_check_reports_h3_working(): void
    {
        $this->artisan('dispatch:check')
            ->expectsOutputToContain('h3')
            ->assertExitCode(ini_get('ffi.enable') === '1' ? 0 : 1);
    }

    #[Test]
    public function the_readiness_check_fails_when_ffi_is_restricted_for_web_requests(): void
    {
        $output = $this->withoutMockingConsoleOutput()
            ->artisan('dispatch:check --json');

        $payload = json_decode(Artisan::output(), true);

        $this->assertArrayHasKey('ffi_enable', $payload['checks']);

        /*
         * The false green this command exists to prevent.
         *
         * FFI is always available to the CLI SAPI, so a container entrypoint
         * running this check would otherwise report a healthy H3 and then hand
         * traffic to php-fpm, where ffi.enable="preload" blocks it and every
         * dispatch request answers 503. The check has to judge the setting,
         * not its own experience of it.
         */
        $enabled = in_array(strtolower((string) ini_get('ffi.enable')), ['1', 'true', 'on'], true);

        $this->assertSame($enabled, $payload['checks']['ffi_enable']['ok']);
        $this->assertSame($enabled, $payload['ready']);

        if (! $enabled) {
            $this->assertStringContainsString('web SAPIs', $payload['checks']['ffi_enable']['detail']);
        }
    }

    #[Test]
    public function the_readiness_check_confirms_the_database_session_is_utc(): void
    {
        $this->withoutMockingConsoleOutput()->artisan('dispatch:check --json');
        $payload = json_decode(Artisan::output(), true);

        // A connection that inherited the host's zone makes every now()
        // comparison wrong by the local offset, which reads as dispatch offers
        // expiring before they were created.
        $this->assertTrue($payload['checks']['database_timezone']['ok']);
        $this->assertSame('UTC', $payload['checks']['database_timezone']['detail']);
    }

    #[Test]
    public function the_readiness_check_verifies_h3_by_doing_real_work(): void
    {
        $this->withoutMockingConsoleOutput()->artisan('dispatch:check --json');
        $payload = json_decode(Artisan::output(), true);

        // A library that loads but returns nonsense is worse than one that
        // fails to load, so the check converts a known coordinate and counts
        // the ring rather than asking whether the binding initialised.
        $this->assertTrue($payload['checks']['h3']['ok']);
        $this->assertStringContainsString('88838e32c9fffff', $payload['checks']['h3']['detail']);
    }

    #[Test]
    public function the_health_endpoint_reports_dispatch_availability(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.dispatch_available', true)
            // Named so nothing downstream can present a grid approximation as
            // road routing.
            ->assertJsonPath('data.route_estimator.name', 'h3-grid')
            ->assertJsonPath('data.route_estimator.simulated', true);
    }

    #[Test]
    public function the_health_endpoint_degrades_rather_than_lying_when_h3_is_gone(): void
    {
        $this->app->instance(H3Index::class, new UnavailableH3Index);

        $response = $this->getJson('/api/v1/health')->assertStatus(503);

        $response->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.dispatch_available', false);

        // A health probe is reachable by anyone, so it says that dispatch is
        // unavailable without describing why.
        $this->assertStringNotContainsString('ffi', strtolower($response->getContent()));
        $this->assertStringNotContainsString('library', strtolower($response->getContent()));
    }

    #[Test]
    public function dispatch_refuses_rather_than_falling_back_when_h3_is_unavailable(): void
    {
        $h3 = new UnavailableH3Index;

        $this->assertFalse($h3->isConfigured());

        // The alternative would be matching drivers within a circular radius
        // and still calling it hexagonal dispatch, which would make every
        // explanation the admin portal gives about a dispatch decision untrue.
        $this->expectException(H3NotConfiguredException::class);
        $h3->gridDisk('88838e32c9fffff', 1);
    }

    #[Test]
    public function the_three_h3_failures_are_reported_distinctly(): void
    {
        // Each has a different remedy, and "H3 is unavailable" sends whoever
        // is on call looking in the wrong place.
        $this->assertSame(
            H3NotConfiguredException::EXTENSION_MISSING,
            H3NotConfiguredException::extensionMissing()->reason
        );
        $this->assertSame(
            H3NotConfiguredException::FFI_RESTRICTED,
            H3NotConfiguredException::ffiRestricted()->reason
        );
        $this->assertSame(
            H3NotConfiguredException::LIBRARY_UNAVAILABLE,
            H3NotConfiguredException::libraryUnavailable()->reason
        );

        $this->assertStringContainsString('H3_LIBRARY_PATH', H3NotConfiguredException::libraryUnavailable()->getMessage());
        $this->assertStringContainsString('ffi.enable', H3NotConfiguredException::ffiRestricted()->getMessage());
    }
}
