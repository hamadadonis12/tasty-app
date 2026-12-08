<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * On Kubernetes no Caddy keeps the admin API and the metrics off the
 * internet; the API itself does, for requests naming the public host.
 */
final class PublicHostTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();
        config(['monitoring.metrics_token' => 'scrape-secret']);
    }

    #[Test]
    public function the_admin_api_and_metrics_are_not_found_on_the_public_host(): void
    {
        config(['app.public_api_host' => 'api.example.test']);

        $this->actingAs($this->admin)->getJson('http://api.example.test/api/v1/admin/accounts?search=ops')
            ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->actingAs($this->admin)->getJson('http://API.Example.Test/api/v1/admin')->assertNotFound();
        $this->withToken('scrape-secret')->get('http://api.example.test/api/v1/system/metrics')->assertNotFound();
    }

    #[Test]
    public function inside_the_cluster_they_still_work(): void
    {
        config(['app.public_api_host' => 'api.example.test']);

        // The admin console and Prometheus use the service name.
        $this->actingAs($this->admin)->getJson('http://tastylife-api:8080/api/v1/admin/accounts?search=ops')->assertOk();
        $this->withToken('scrape-secret')->get('http://tastylife-api:8080/api/v1/system/metrics')->assertOk();
    }

    #[Test]
    public function everything_else_on_the_public_host_is_untouched(): void
    {
        config(['app.public_api_host' => 'api.example.test']);

        $this->actingAs($this->admin)->getJson('http://api.example.test/api/v1/auth/me')->assertOk();
        $this->getJson('http://api.example.test/api/v1/health/live')->assertOk();
    }

    #[Test]
    public function with_no_public_host_set_nothing_is_hidden(): void
    {
        config(['app.public_api_host' => '']);

        $this->actingAs($this->admin)->getJson('http://api.example.test/api/v1/admin/accounts?search=ops')->assertOk();
    }
}
