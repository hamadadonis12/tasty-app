<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Monitoring\RequestMetrics;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['cache.default' => 'array', 'monitoring.metrics_token' => 'scrape-secret']);
    }

    #[Test]
    public function every_api_request_is_counted_and_server_errors_separately(): void
    {
        Route::middleware('api')->get('/api/v1/__boom', fn () => throw new \RuntimeException('boom'));

        $this->getJson('/api/v1/health/live')->assertOk();
        $this->getJson('/api/v1/__boom')->assertStatus(500);

        $window = app(RequestMetrics::class)->window(5);
        $this->assertSame(2, $window['requests']);
        $this->assertSame(1, $window['server_errors']);
    }

    #[Test]
    public function the_metrics_endpoint_is_absent_without_the_token(): void
    {
        $this->get('/api/v1/system/metrics')->assertNotFound();
        $this->withToken('wrong')->get('/api/v1/system/metrics')->assertNotFound();

        config(['monitoring.metrics_token' => '']);
        $this->withToken('')->get('/api/v1/system/metrics')->assertNotFound();
    }

    #[Test]
    public function the_metrics_endpoint_speaks_prometheus(): void
    {
        $this->getJson('/api/v1/health/live');

        $body = $this->withToken('scrape-secret')->get('/api/v1/system/metrics')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=UTF-8')
            ->getContent();

        $this->assertMatchesRegularExpression('/^tastylife_http_requests [1-9]\d*$/m', $body);
        $this->assertStringContainsString('# TYPE tastylife_stranded_orders gauge', $body);
    }

    #[Test]
    public function a_quiet_system_raises_nothing(): void
    {
        Log::spy();

        $this->artisan('ops:monitor')->expectsOutput('All clear.')->assertSuccessful();

        Log::shouldNotHaveReceived('channel');
    }

    #[Test]
    public function an_order_nobody_has_carried_for_ten_minutes_raises_an_alert_once(): void
    {
        Order::factory()->create([
            'branch_id' => Branch::factory()->create()->id,
            'status' => OrderStatus::Ready,
            'ready_at' => now()->subMinutes(12),
        ]);

        $channel = \Mockery::mock();
        $channel->shouldReceive('critical')->once()->withArgs(fn ($message, $context) => str_contains($message, 'Dispatch may be failing') && $context['alert'] === 'stranded_orders');
        Log::shouldReceive('channel')->with('alerts')->once()->andReturn($channel);

        $this->artisan('ops:monitor')->assertSuccessful();
        // A minute later the problem is still there; the alert is not repeated.
        $this->artisan('ops:monitor')->assertSuccessful();
    }

    #[Test]
    public function a_high_error_rate_raises_an_alert(): void
    {
        $metrics = app(RequestMetrics::class);
        foreach (range(1, 60) as $i) {
            $metrics->record($i <= 6 ? 500 : 200, 20);
        }

        $channel = \Mockery::mock();
        $channel->shouldReceive('critical')->once()->withArgs(fn ($message) => str_contains($message, '10.0% of API requests failed'));
        Log::shouldReceive('channel')->with('alerts')->once()->andReturn($channel);

        $this->artisan('ops:monitor')->assertSuccessful();
    }

    #[Test]
    public function a_handful_of_requests_is_not_enough_to_judge_a_rate(): void
    {
        $metrics = app(RequestMetrics::class);
        $metrics->record(500, 20);
        $metrics->record(500, 20);

        Log::spy();
        $this->artisan('ops:monitor')->expectsOutput('All clear.');
    }
}
