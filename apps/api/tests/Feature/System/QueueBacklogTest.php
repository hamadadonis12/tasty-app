<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Monitoring\QueueBacklog;
use App\Jobs\DispatchReadyOrder;
use App\Jobs\SendOtpSms;
use App\Jobs\SendPasswordReset;
use App\Jobs\SendPushNotification;
use App\Jobs\WorkerHeartbeat;
use App\Mail\PasswordResetLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Named queues (audit NF-070) and the backlog on each (audit NF-068).
 */
final class QueueBacklogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'monitoring.metrics_token' => 'scrape-secret', 'monitoring.backups_path' => '']);
    }

    #[Test]
    public function each_job_goes_to_its_own_queue(): void
    {
        Queue::fake();

        DispatchReadyOrder::dispatch(1);
        SendOtpSms::dispatch('+243810000001', 'code');
        SendPasswordReset::dispatch('someone@example.com');
        WorkerHeartbeat::dispatch('sms');

        Queue::assertPushedOn('dispatch', DispatchReadyOrder::class);
        Queue::assertPushedOn('sms', SendOtpSms::class);
        Queue::assertPushedOn('notifications', SendPasswordReset::class);
        Queue::assertPushedOn('sms', WorkerHeartbeat::class);
        $this->assertSame('notifications', config('queue.routes')[SendPushNotification::class]);
    }

    #[Test]
    public function queued_emails_go_to_the_notifications_queue(): void
    {
        config(['queue.default' => 'database']);

        Mail::to('owner@example.com')->queue(new PasswordResetLink(User::factory()->create(), 'https://example.com/reset'));

        $this->assertSame(['notifications'], DB::table('jobs')->pluck('queue')->all());
    }

    #[Test]
    public function the_backlog_is_measured_per_queue_with_the_oldest_wait(): void
    {
        config(['queue.default' => 'database']);

        $this->travel(-3)->minutes();
        SendOtpSms::dispatch('+243810000001', 'code');
        $this->travelBack();
        SendOtpSms::dispatch('+243810000002', 'code');
        DispatchReadyOrder::dispatch(7)->delay(now()->addMinutes(5));

        $backlog = app(QueueBacklog::class)->read();

        $this->assertSame(2, $backlog['sms']['waiting']);
        $this->assertEqualsWithDelta(180, $backlog['sms']['oldest_wait_seconds'], 5);
        $this->assertSame(0, $backlog['dispatch']['waiting']);
        $this->assertSame(1, $backlog['dispatch']['delayed']);
        $this->assertSame(0, $backlog['notifications']['oldest_wait_seconds']);
    }

    #[Test]
    public function the_metrics_endpoint_reports_each_queue(): void
    {
        config(['queue.default' => 'database']);
        SendOtpSms::dispatch('+243810000001', 'code');

        $body = $this->withToken('scrape-secret')->get('/api/v1/system/metrics')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/^tastylife_queued_jobs 1$/m', $body);
        $this->assertMatchesRegularExpression('/^tastylife_queue_waiting\{queue="sms"\} 1$/m', $body);
        $this->assertMatchesRegularExpression('/^tastylife_queue_waiting\{queue="dispatch"\} 0$/m', $body);
        $this->assertMatchesRegularExpression('/^tastylife_queue_oldest_wait_seconds\{queue="sms"\} \d+$/m', $body);
    }

    #[Test]
    public function a_code_waiting_too_long_raises_an_alert(): void
    {
        config(['queue.default' => 'database']);
        $this->travel(-2)->minutes();
        SendOtpSms::dispatch('+243810000001', 'code');
        $this->travelBack();

        $channel = \Mockery::mock();
        $channel->shouldReceive('critical')->once()->withArgs(fn ($message, $context) => $context['alert'] === 'queue:sms'
            && str_contains($message, 'sign-in codes'));
        Log::shouldReceive('channel')->with('alerts')->once()->andReturn($channel);
        Log::shouldReceive('warning')->never();

        $this->artisan('ops:monitor')->assertSuccessful();
    }

    #[Test]
    public function a_long_line_raises_an_alert_even_when_it_is_fresh(): void
    {
        config(['queue.default' => 'database', 'monitoring.alerts.queue_waiting' => 3]);
        foreach (range(1, 3) as $i) {
            SendPasswordReset::dispatch("p{$i}@example.com");
        }

        $channel = \Mockery::mock();
        $channel->shouldReceive('critical')->once()->withArgs(fn ($message, $context) => $context['alert'] === 'queue:notifications');
        Log::shouldReceive('channel')->with('alerts')->once()->andReturn($channel);

        $this->artisan('ops:monitor')->assertSuccessful();
    }

    #[Test]
    public function a_stale_heartbeat_read_back_from_redis_as_a_string_still_raises_the_alert(): void
    {
        // As Redis returns them: strings, not ints.
        Cache::put(WorkerHeartbeat::cacheKey('dispatch'), (string) now()->subMinutes(11)->getTimestamp());
        Cache::put(WorkerHeartbeat::cacheKey('sms'), (string) now()->getTimestamp());

        $channel = \Mockery::mock();
        $channel->shouldReceive('critical')->once()->withArgs(fn ($message, $context) => $context['alert'] === 'worker:dispatch');
        Log::shouldReceive('channel')->with('alerts')->once()->andReturn($channel);

        $this->artisan('ops:monitor')->assertSuccessful();
    }

    #[Test]
    public function a_queue_no_worker_has_served_for_ten_minutes_raises_an_alert(): void
    {
        (new WorkerHeartbeat('dispatch'))->handle();
        (new WorkerHeartbeat('sms'))->handle();
        $this->travel(11)->minutes();
        (new WorkerHeartbeat('sms'))->handle();

        $channel = \Mockery::mock();
        $channel->shouldReceive('critical')->once()->withArgs(fn ($message, $context) => $context['alert'] === 'worker:dispatch'
            && str_contains($message, 'offered to drivers'));
        Log::shouldReceive('channel')->with('alerts')->once()->andReturn($channel);

        $this->artisan('ops:monitor')->assertSuccessful();
    }

    #[Test]
    public function the_worker_health_check_covers_each_of_its_queues(): void
    {
        Cache::flush();
        $this->artisan('ops:service-check worker --queue=dispatch --queue=sms')->assertFailed();

        (new WorkerHeartbeat('dispatch'))->handle();
        $this->artisan('ops:service-check worker --queue=dispatch --queue=sms')
            ->expectsOutputToContain('No heartbeat on the sms queue')
            ->assertFailed();

        (new WorkerHeartbeat('sms'))->handle();
        $this->artisan('ops:service-check worker --queue=dispatch --queue=sms')->assertSuccessful();
        // Without --queue, any worker's heartbeat will do, as before.
        $this->artisan('ops:service-check worker')->assertSuccessful();
    }

    #[Test]
    public function redis_close_to_its_memory_cap_raises_an_alert_and_is_published(): void
    {
        // Audit NF-083: at the cap the live Redis refuses writes.
        config(['session.driver' => 'redis']);
        $connection = \Mockery::mock();
        $connection->shouldReceive('command')->with('info', ['memory'])
            ->andReturn(['used_memory' => 450 * 1048576, 'maxmemory' => 512 * 1048576]);
        Redis::shouldReceive('connection')->andReturn($connection);

        $body = $this->withToken('scrape-secret')->get('/api/v1/system/metrics')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/^tastylife_redis_memory_max_bytes 536870912$/m', $body);

        $channel = \Mockery::mock();
        $channel->shouldReceive('critical')->once()->withArgs(fn ($message, $context) => $context['alert'] === 'redis_memory'
            && str_contains($message, '88%'));
        Log::shouldReceive('channel')->with('alerts')->once()->andReturn($channel);

        $this->artisan('ops:monitor')->assertSuccessful();
    }
}
