<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Devices\PushHealth;
use App\Application\Monitoring\HealthSignals;
use App\Jobs\WorkerHeartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Sentry\Severity;

/**
 * Raise an alert when something an on-call person should act on is true.
 *
 * Runs every minute from the scheduler. Alerts go to the `alerts` log
 * channel - Slack when LOG_SLACK_WEBHOOK_URL is set, the log file otherwise -
 * and to Sentry when it is configured. Each alert is raised once per
 * repeat window, so a lasting problem is a reminder every fifteen minutes
 * rather than a message every minute.
 */
final class MonitorHealth extends Command
{
    protected $signature = 'ops:monitor';

    protected $description = 'Check error rate, slow responses, stranded orders, failed jobs and queue backlog; alert when over threshold';

    /** What the people waiting see, per queue, for the alert text. */
    private const WHAT_WAITS = [
        'dispatch' => 'Ready orders are not being offered to drivers.',
        'sms' => 'Customers and drivers are not getting their sign-in codes.',
        'notifications' => 'Push messages and emails are late.',
        'default' => 'Background work is late.',
    ];

    /**
     * Push problems worth waking someone for (Push health page, owner
     * request 13 Dec 2026). "No phone has a token yet" and "Kafka is not
     * set up" are shown on the page only: both are normal before launch.
     */
    private const PUSH_ALERTS = [
        'switched_off' => 'The push-notifications switch (admin console, Switches) is off (or on for only some people): order and offer pushes are not sent.',
        'api_fcm_missing' => 'Push notifications are not sent: Kafka is not set up and FCM_CREDENTIALS is not set on the API.',
        'service_never_heard' => 'The push service has never reported. Is the push-notifications container running, and the push-results reader?',
        'service_silent' => 'No word from the push service for over five minutes: phones are probably not getting notifications. Check the push-notifications and push-results containers.',
        'service_not_reading' => 'The push service is running but not reading notifications from Kafka.',
        'fcm_missing' => 'The push service has no Firebase key (FCM_CREDENTIALS): iPhone and Android notifications are not sent.',
        'apple_key_missing' => 'Apple refused Firebase for iPhone notifications: upload the Apple key (.p8) in Firebase > Project settings > Cloud Messaging.',
        'handover_failing' => 'Push notifications could not be handed over to Kafka in the last hour and were not sent.',
        'outbox_backlog' => 'Campaign push notifications have been waiting over five minutes to reach Kafka. Is the outbox-relay container running?',
    ];

    public function handle(HealthSignals $health, PushHealth $push): int
    {
        $signals = $health->read();
        $limits = config('monitoring.alerts');
        $alerts = [];

        if ($signals['requests'] >= $limits['min_requests']) {
            if ($signals['error_rate'] >= $limits['error_rate']) {
                $alerts['error_rate'] = sprintf('%.1f%% of API requests failed with a server error in the last %d minutes (%d of %d).',
                    $signals['error_rate'] * 100, $signals['window_minutes'], $signals['server_errors'], $signals['requests']);
            }

            if ($signals['slow_rate'] >= $limits['slow_rate']) {
                $alerts['slow_rate'] = sprintf('%.1f%% of API requests took over %d ms in the last %d minutes.',
                    $signals['slow_rate'] * 100, config('monitoring.slow_request_ms'), $signals['window_minutes']);
            }
        }

        if ($signals['stranded_orders'] >= $limits['stranded_orders']) {
            $alerts['stranded_orders'] = sprintf('%d ready order(s) have had nobody to carry them for over %d minutes. Dispatch may be failing.',
                $signals['stranded_orders'], $limits['stranded_order_minutes']);
        }

        if ($signals['failed_jobs'] >= $limits['failed_jobs']) {
            $alerts['failed_jobs'] = sprintf('%d queued job(s) failed in the last %d minutes.', $signals['failed_jobs'], $signals['window_minutes']);
        }

        // Redis nearly full: at its cap it refuses writes (audit NF-083).
        $redis = $signals['redis_memory'];

        if ($redis !== null && $redis['max_bytes'] > 0 && (float) $limits['redis_memory_ratio'] <= $redis['used_bytes'] / $redis['max_bytes']) {
            $alerts['redis_memory'] = sprintf('Redis is using %d%% of its memory cap (%d MB of %d MB). At the cap it refuses new jobs, sessions and cache entries; raise REDIS_MAXMEMORY or find what is filling it.',
                (int) round(100 * $redis['used_bytes'] / $redis['max_bytes']), intdiv($redis['used_bytes'], 1048576), intdiv($redis['max_bytes'], 1048576));
        }

        // A backup that silently stopped is found out here, not on the day
        // it is needed (audit NF-071).
        $backup = $this->backupProblem();

        if ($backup !== null) {
            $alerts['backup'] = $backup;
        }

        // A worker stopped handling jobs (audits NF-069, NF-070): checked per
        // queue, since each worker serves only some of them.
        foreach (array_keys($signals['queues']) as $queue) {
            // A string from Redis, an int from the array store (see ServiceCheck).
            $beat = Cache::get(WorkerHeartbeat::cacheKey($queue));

            if (is_numeric($beat) && (int) $beat < now()->getTimestamp() - 600) {
                $alerts["worker:{$queue}"] = sprintf('No worker has taken a job from the %s queue for over 10 minutes. %s',
                    $queue, self::WHAT_WAITS[$queue] ?? 'Its jobs are not running.');
            }
        }

        // Work piling up on a queue, or waiting too long (audit NF-068).
        foreach ($signals['queues'] as $queue => $figures) {
            if ($figures['waiting'] === null) {
                $alerts["queue:{$queue}"] = "The {$queue} queue could not be read. Is Redis running?";

                continue;
            }

            $maxWait = (int) ($limits['queue_wait_seconds'][$queue] ?? 300);

            if ($figures['waiting'] >= $limits['queue_waiting'] || $figures['oldest_wait_seconds'] > $maxWait) {
                $alerts["queue:{$queue}"] = sprintf('%d job(s) waiting on the %s queue; the oldest has waited %d seconds (limit %d). %s',
                    $figures['waiting'], $queue, $figures['oldest_wait_seconds'], $maxWait,
                    self::WHAT_WAITS[$queue] ?? 'Its jobs are late.');
            }
        }

        // A development machine without Kafka or Firebase is not an outage.
        $pushProblems = config('services.kafka.brokers') !== [] || app()->isProduction() ? $push->problems() : [];
        foreach ($pushProblems as $problem) {
            if (isset(self::PUSH_ALERTS[$problem])) {
                $alerts["push:{$problem}"] = self::PUSH_ALERTS[$problem].' See Push health in the admin console.';
            }
        }

        foreach ($alerts as $name => $message) {
            $this->raise($name, $message, $signals);
        }

        $this->line($alerts === [] ? 'All clear.' : count($alerts).' alert(s) raised.');

        return self::SUCCESS;
    }

    private function backupProblem(): ?string
    {
        $path = (string) config('monitoring.backups_path');

        if ($path === '' || ! is_dir($path)) {
            return null;
        }

        if (is_file($path.'/LAST_FAILURE')) {
            return 'The last backup failed: '.trim((string) file_get_contents($path.'/LAST_FAILURE'));
        }

        $newest = 0;

        foreach (glob($path.'/tastylife-*.dump') ?: [] as $file) {
            $newest = max($newest, (int) filemtime($file));
        }

        $maxAge = (int) config('monitoring.alerts.backup_max_age_hours');

        if ($newest < now()->subHours($maxAge)->getTimestamp()) {
            return $newest === 0
                ? 'There is no database backup on the server.'
                : sprintf('The newest database backup is more than %d hours old.', $maxAge);
        }

        return null;
    }

    /** @param  array<string, mixed>  $signals */
    private function raise(string $name, string $message, array $signals): void
    {
        $this->warn($message);

        if (! Cache::add("ops:alert:{$name}", true, now()->addMinutes((int) config('monitoring.alerts.repeat_after_minutes')))) {
            return;
        }

        Log::channel('alerts')->critical($message, ['alert' => $name, 'signals' => $signals]);

        if (app()->bound('sentry') && config('sentry.dsn')) {
            \Sentry\captureMessage("[{$name}] {$message}", Severity::fatal());
        }
    }
}
