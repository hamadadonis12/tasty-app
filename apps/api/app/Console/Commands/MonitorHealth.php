<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Monitoring\HealthSignals;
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

    protected $description = 'Check error rate, slow responses, stranded orders and failed jobs; alert when over threshold';

    public function handle(HealthSignals $health): int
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

        foreach ($alerts as $name => $message) {
            $this->raise($name, $message, $signals);
        }

        $this->line($alerts === [] ? 'All clear.' : count($alerts).' alert(s) raised.');

        return self::SUCCESS;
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
