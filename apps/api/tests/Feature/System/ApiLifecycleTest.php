<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ApiLifecycleTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_deprecated_route_says_so_and_when_it_goes(): void
    {
        Route::middleware(['api', 'deprecated:2026-11-10,2027-05-10'])->get('/api/v1/__old', fn () => ['ok' => true]);

        $this->getJson('/api/v1/__old')
            ->assertOk()
            ->assertHeader('Deprecation', '@1794268800')
            ->assertHeader('Sunset', 'Mon, 10 May 2027 00:00:00 GMT');
    }

    #[Test]
    public function an_app_below_the_minimum_must_update(): void
    {
        foreach (['android', 'ios'] as $platform) {
            config(["client_config.versions.driver.{$platform}.minimum" => '1.3.0', "client_config.versions.driver.{$platform}.latest" => '1.5.2']);
        }

        $this->getJson('/api/v1/app/version?app=driver&version=1.2.9')
            ->assertOk()
            ->assertJsonPath('data.update_required', true);

        $this->getJson('/api/v1/app/version?app=driver&version=1.4.0')
            ->assertJsonPath('data.update_required', false)
            ->assertJsonPath('data.update_available', true);

        $this->getJson('/api/v1/app/version?app=driver&version=1.10.0')
            ->assertJsonPath('data.update_available', false);
    }

    #[Test]
    public function the_version_is_checked_as_a_version(): void
    {
        $this->getJson('/api/v1/app/version?app=driver&version=latest')->assertStatus(422);
        $this->getJson('/api/v1/app/version?app=kitchen&version=1.0.0')->assertStatus(422);
    }

    /**
     * The limits come from the console's "App settings" (ClientConfig), the
     * same values GET /system/config serves, not from a settings file.
     */
    #[Test]
    public function the_version_check_follows_what_an_admin_saved_on_the_console(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();

        $this->getJson('/api/v1/app/version?app=customer&version=1.0.0')
            ->assertOk()
            ->assertJsonPath('data', ['minimum' => '1.0.0', 'latest' => '1.0.0', 'update_required' => false, 'update_available' => false]);

        $this->actingAs($admin)->putJson('/api/v1/admin/app-settings', [
            'versions' => ['customer' => [
                'android' => ['minimum' => '1.4.0', 'latest' => '1.5.0', 'force' => true],
                'ios' => ['minimum' => '1.2.0', 'latest' => '1.5.0', 'force' => false],
            ]],
        ])->assertOk();

        // Android forces 1.4.0.
        $this->getJson('/api/v1/app/version?app=customer&platform=android&version=1.3.0')
            ->assertJsonPath('data.minimum', '1.4.0')
            ->assertJsonPath('data.update_required', true);

        // iPhone is below its minimum, but not forced there: only a prompt.
        $this->getJson('/api/v1/app/version?app=customer&platform=ios&version=1.1.0')
            ->assertJsonPath('data.minimum', '1.2.0')
            ->assertJsonPath('data.update_required', false)
            ->assertJsonPath('data.update_available', true);

        // An older app that does not say its system gets the gentler limits.
        $this->getJson('/api/v1/app/version?app=customer&version=1.3.0')
            ->assertJsonPath('data.minimum', '1.2.0')
            ->assertJsonPath('data.latest', '1.5.0')
            ->assertJsonPath('data.update_required', false)
            ->assertJsonPath('data.update_available', true);

        // The driver app's limits are untouched.
        $this->getJson('/api/v1/app/version?app=driver&version=1.0.0')->assertJsonPath('data.update_available', false);

        $this->getJson('/api/v1/app/version?app=customer&platform=windows&version=1.0.0')->assertStatus(422);
    }
}
