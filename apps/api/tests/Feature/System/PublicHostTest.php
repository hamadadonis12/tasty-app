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
 * internet; the API itself does, for any request not made by an internal
 * name (PR #60 review, tracker NF-163: it used to refuse the public host by
 * name only).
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
    public function any_other_public_name_or_address_is_refused_too(): void
    {
        // NF-163: only the public host itself used to be refused.
        config(['app.public_api_host' => 'api.example.test']);

        foreach ([
            'http://restaurant.example.test',
            'http://api.example.test.evil.test',
            'http://41.243.12.10',          // a public address (documentation
            'http://[2c0f:f000::10]:8080',  // ranges are not global, so not used)
            'http://tastylife-api.example',
        ] as $base) {
            $this->actingAs($this->admin)->getJson($base.'/api/v1/admin/accounts?search=ops')->assertNotFound();
            $this->withToken('scrape-secret')->get($base.'/api/v1/system/metrics')->assertNotFound();
        }

        // Everything else on those names is untouched.
        $this->getJson('http://41.243.12.10/api/v1/health/live')->assertOk();
    }

    #[Test]
    public function every_internal_name_the_deployments_use_still_works(): void
    {
        config(['app.public_api_host' => 'api.example.test']);

        foreach ([
            'http://web:8080',                                            // single server, compose
            'http://prod-tastylife-api:8080',                             // the Helm chart's service
            'http://prod-tastylife-api.tastylife.svc.cluster.local:8080', // its full cluster name
            'http://10.42.0.17:8080',                                     // a pod, as Prometheus scrapes it
            'http://100.64.3.9:8080',                                     // pod networks in 100.64/10
            'http://[fd00::17]:8080',
            'http://localhost',
        ] as $base) {
            $this->actingAs($this->admin)->getJson($base.'/api/v1/admin/accounts?search=ops')->assertOk();
            $this->withToken('scrape-secret')->get($base.'/api/v1/system/metrics')->assertOk();
        }
    }

    #[Test]
    public function a_request_line_naming_one_host_and_a_header_another_is_refused(): void
    {
        // NF-163: an edge that routes an absolute-form request line
        // ("GET https://api.example.test/api/v1/admin/...") by its host but
        // passes the client's Host header on says which name it routed by in
        // X-Forwarded-Host. Trusted or not, a public name there is refused.
        config(['app.public_api_host' => 'api.example.test']);

        $this->actingAs($this->admin)->withHeaders(['X-Forwarded-Host' => 'api.example.test'])
            ->getJson('http://tastylife-api:8080/api/v1/admin/accounts?search=ops')->assertNotFound();
        $this->actingAs($this->admin)->withHeaders(['X-Forwarded-Host' => 'tastylife-api, api.example.test'])
            ->getJson('http://tastylife-api:8080/api/v1/admin/accounts?search=ops')->assertNotFound();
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
