<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Offers that lapse must be closed, or the delivery is stranded: dispatch will
 * not re-offer to a driver who still holds an open offer, so an order whose
 * offer merely timed out stops being dispatched to anyone at all.
 */
Schedule::command('dispatch:sweep')->everyMinute()->withoutOverlapping();

/*
 * Promotions start and expire on their schedule. The ordering re-checks the
 * window itself, so a late run cannot honour an expired promotion - this keeps
 * what an administrator sees in the portal honest.
 */
Schedule::command('promotions:reconcile')->everyFiveMinutes()->withoutOverlapping();

/*
 * Expired tokens are refused at once, but their rows stay until removed.
 */
Schedule::command('sanctum:prune-expired --hours=24')->daily()->withoutOverlapping();

/*
 * Automatic clean-up of the tables that otherwise grow forever: realtime
 * events, idempotency keys, one-time codes, abandoned signups and position
 * history. Each model states its own retention in prunable().
 */
Schedule::command('model:prune')->daily()->withoutOverlapping();

/*
 * Position history is partitioned by day. Run often enough that tomorrow's
 * partition always exists before midnight, and expired days are dropped whole.
 */
Schedule::command('locations:partitions')->hourly()->withoutOverlapping();

/*
 * Alerts: error rate, slow responses, stranded orders, failed jobs. See
 * config/monitoring.php for the thresholds.
 */
Schedule::command('ops:monitor')->everyMinute()->withoutOverlapping();

/*
 * The audit trail: each day copied to the archive store after it ends, and
 * rows past the retention period (and archived) removed monthly.
 */
Schedule::command('audit:archive')->dailyAt('00:30')->timezone('UTC')->withoutOverlapping();
Schedule::command('audit:prune')->monthlyOn(1, '02:00')->timezone('UTC')->withoutOverlapping();
