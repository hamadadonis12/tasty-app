<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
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

    #[Test]
    public function a_trailing_dot_or_a_port_does_not_get_past_it(): void
    {
        // PR #53 review, finding 5.
        config(['app.public_api_host' => 'api.example.test']);

        $this->actingAs($this->admin)->getJson('http://api.example.test./api/v1/admin/accounts?search=ops')->assertNotFound();
        $this->actingAs($this->admin)->getJson('http://api.example.test.:443/api/v1/admin/accounts?search=ops')->assertNotFound();
        $this->withToken('scrape-secret')->get('http://API.EXAMPLE.TEST.:8443/api/v1/system/metrics')->assertNotFound();
        // The setting may be written with a dot or capitals too.
        config(['app.public_api_host' => 'API.example.test.']);
        $this->actingAs($this->admin)->getJson('http://api.example.test/api/v1/admin/accounts?search=ops')->assertNotFound();
    }

    #[Test]
    public function a_forwarded_host_cannot_open_them_on_the_public_host(): void
    {
        config(['app.public_api_host' => 'api.example.test']);
        TrustProxies::at('*');

        try {
            // Reached the public host, claims to be the service name.
            $this->actingAs($this->admin)->withHeaders(['X-Forwarded-Host' => 'tastylife-api'])
                ->getJson('http://api.example.test/api/v1/admin/accounts?search=ops')->assertNotFound();

            // A trusted proxy says the client asked for the public host.
            $this->actingAs($this->admin)->withHeaders(['X-Forwarded-Host' => 'api.example.test.'])
                ->getJson('http://tastylife-api:8080/api/v1/admin/accounts?search=ops')->assertNotFound();

            // Inside the cluster with nothing forwarded it still works.
            $this->actingAs($this->admin)->withHeaders(['X-Forwarded-Host' => 'tastylife-api'])
                ->getJson('http://tastylife-api:8080/api/v1/admin/accounts?search=ops')->assertOk();
        } finally {
            TrustProxies::flushState();
        }
    }
}
