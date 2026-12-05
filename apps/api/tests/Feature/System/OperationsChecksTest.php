<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Jobs\WorkerHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Health checks for the background services, backup alerts and the public
 * health probe (audits NF-069, NF-071, NF-019, NF-072).
 */
final class OperationsChecksTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_worker_check_fails_until_a_heartbeat_job_has_run(): void
    {
        Cache::forget('ops:heartbeat:worker');
        $this->artisan('ops:service-check worker')->assertFailed();

        (new WorkerHeartbeat)->handle();
        $this->artisan('ops:service-check worker')->assertSuccessful();

        $this->travel(6)->minutes();
        $this->artisan('ops:service-check worker')->assertFailed();
    }

    #[Test]
    public function the_scheduler_check_needs_a_recent_heartbeat(): void
    {
        Cache::forget('ops:heartbeat:scheduler');
        $this->artisan('ops:service-check scheduler')->assertFailed();

        Cache::put('ops:heartbeat:scheduler', now()->getTimestamp());
        $this->artisan('ops:service-check scheduler')->assertSuccessful();
    }

    #[Test]
    public function a_heartbeat_read_back_from_redis_as_a_string_still_counts(): void
    {
        // Redis returns a stored number as a string. Production and staging
        // cache in Redis; the tests use the array store, which keeps the int.
        Cache::put('ops:heartbeat:scheduler', (string) now()->getTimestamp());
        $this->artisan('ops:service-check scheduler')->assertSuccessful();

        Cache::put(WorkerHeartbeat::cacheKey('dispatch'), (string) now()->getTimestamp());
        $this->artisan('ops:service-check worker --queue=dispatch')->assertSuccessful();

        $this->travel(6)->minutes();
        $this->artisan('ops:service-check worker --queue=dispatch')->assertFailed();
    }

    #[Test]
    public function the_reverb_check_fails_when_nothing_listens(): void
    {
        $this->artisan('ops:service-check reverb --port=1')->assertFailed();
    }

    #[Test]
    public function a_failed_or_missing_backup_raises_an_alert(): void
    {
        $dir = sys_get_temp_dir().'/tl-backups-'.uniqid();
        mkdir($dir);
        config(['monitoring.backups_path' => $dir]);

        Log::shouldReceive('channel')->with('alerts')->andReturnSelf();
        Log::shouldReceive('critical')->once()->withArgs(fn (string $m) => str_contains($m, 'no database backup'));
        $this->artisan('ops:monitor')->assertSuccessful();

        touch($dir.'/tastylife-20261202T000000Z.dump');
        file_put_contents($dir.'/LAST_FAILURE', 'backup FAILED at line 30');
        Cache::flush();

        Log::shouldReceive('critical')->once()->withArgs(fn (string $m) => str_contains($m, 'last backup failed'));
        $this->artisan('ops:monitor')->assertSuccessful();

        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);
    }

    #[Test]
    public function in_production_the_public_health_probe_names_no_component(): void
    {
        config(['monitoring.public_health_detail' => false, 'app.version' => 'abc123']);

        $data = $this->getJson('/api/v1/health/ready')->json('data');

        $this->assertSame(['status', 'version'], array_keys($data));
        $this->assertSame('abc123', $data['version']);
    }
}
