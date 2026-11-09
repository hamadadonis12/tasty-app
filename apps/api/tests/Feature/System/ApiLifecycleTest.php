<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ApiLifecycleTest extends TestCase
{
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
        config(['app_versions.driver' => ['minimum' => '1.3.0', 'latest' => '1.5.2']]);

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
}
