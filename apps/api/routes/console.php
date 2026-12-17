<?php

use App\Jobs\WorkerHeartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
 * Every task below locks for a few minutes at most. The default lock lasts
 * 24 hours and lives in Redis, so a scheduler stopped mid-run by a deploy
 * could silently stop the offer sweep and the alerts for a whole day.
 */

/*
 * Offers that lapse must be closed, or the delivery is stranded: dispatch will
 * not re-offer to a driver who still holds an open offer, so an order whose
 * offer merely timed out stops being dispatched to anyone at all.
 */
Schedule::command('dispatch:sweep')->everyMinute()->withoutOverlapping(5);

// Orders waiting against drivers online, per city, for the busy-time
// delivery fee (tracker G-124). A stopped scheduler lets the reading expire.
Schedule::command('dispatch:measure-demand')->everyMinute()->withoutOverlapping(5);

/*
 * Partner webhooks (tracker G-126): the partner-webhooks container sends them
 * within a second; this is the safety net where it does not run (Helm has no
 * such service). In the background (NF-157): a round waits on partners'
 * servers, up to the request timeout each, and the scheduler runs its tasks
 * one after another - in the foreground a slow partner would hold back the
 * order cancellations and releases below.
 */
Schedule::command('partners:webhooks --once')->everyMinute()->withoutOverlapping(5)->runInBackground();

// In-app calls that rang out or ran too long are closed (docs/ops/in-app-calls.md).
Schedule::command('calls:expire')->everyMinute()->withoutOverlapping(5);

// Busy modes and closures that ended by themselves go on the record, and
// orders the automatic acceptance missed are accepted (restaurant ops).
Schedule::command('restaurants:operations')->everyMinute()->withoutOverlapping(5);

// Drivers whose app went quiet stop showing as online (audit NF-044). Every
// minute: on staging drivers showed "Online" 12 to 14 hours after their last
// position (report R1).
Schedule::command('drivers:offline-when-silent')->everyMinute()->withoutOverlapping(5);

// A ready order nobody has taken, or a delivery that stopped moving, goes to
// a person; an order whose silent driver never collected it goes back to
// dispatch (report R1, P3, bug 6; config/dispatch.php).
Schedule::command('deliveries:escalate')->everyMinute()->withoutOverlapping(5);

/*
 * Promotions start and expire on their schedule. The ordering re-checks the
 * window itself, so a late run cannot honour an expired promotion - this keeps
 * what an administrator sees in the portal honest.
 */
Schedule::command('promotions:reconcile')->everyFiveMinutes()->withoutOverlapping(10);

// TastyLife Plus: lapsed payment requests, reminders, renewals and ends
// (docs/ops/tastylife-plus.md).
Schedule::command('plus:run')->everyFifteenMinutes()->withoutOverlapping(10);

// Points and points vouchers that ran out (points rules; never by default).
Schedule::command('loyalty:expire-points')->dailyAt('02:30')->withoutOverlapping(60);

/*
 * Expired tokens are refused at once, but their rows stay until removed.
 */
Schedule::command('sanctum:prune-expired --hours=24')->daily()->withoutOverlapping(60);

/*
 * Automatic clean-up of the tables that otherwise grow forever: realtime
 * events, idempotency keys, one-time codes, abandoned signups, position
 * history, and for finished deliveries driver offers, dispatch runs and
 * handover attempts (audit NF-058, periods in config/retention.php). Each
 * model states its own retention in prunable().
 */
Schedule::command('model:prune')->daily()->withoutOverlapping(60);

/*
 * Position history is partitioned by day. Run often enough that tomorrow's
 * partition always exists before midnight, and expired days are dropped whole.
 */
Schedule::command('locations:partitions')->hourly()->withoutOverlapping(30);

/*
 * Alerts: error rate, slow responses, stranded orders, failed jobs. See
 * config/monitoring.php for the thresholds.
 */
Schedule::command('ops:monitor')->everyMinute()->withoutOverlapping(5);

/*
 * The audit trail: each day copied to the archive store after it ends, and
 * rows past the retention period (and archived) removed monthly.
 */
Schedule::command('audit:archive')->dailyAt('00:30')->timezone('UTC')->withoutOverlapping(60);
// Every archived day still carries a good signature (audit G-70).
Schedule::command('audit:verify')->dailyAt('01:00')->timezone('UTC')->withoutOverlapping(60);
Schedule::command('audit:prune')->monthlyOn(1, '02:00')->timezone('UTC')->withoutOverlapping(60);
// The entry stays; its IP address and personal details go after 90 days
// (audit NF-051, config/audit.php personal_data_days).
Schedule::command('audit:anonymise')->dailyAt('01:30')->timezone('UTC')->withoutOverlapping(60);

/*
 * Failed jobs are kept for a week for investigation, then removed, so the
 * table does not grow for ever.
 */
Schedule::command('queue:prune-failed', ['--hours' => (int) config('retention.failed_jobs_hours', 168)])->daily()->withoutOverlapping(60);

/*
 * Orders no restaurant accepted in time are cancelled, so the customer can
 * order elsewhere (config/orders.php accept_within_minutes).
 */
Schedule::command('orders:cancel-unaccepted')->everyMinute()->withoutOverlapping(5);

// Orders for later go to their restaurant at slot minus preparation and
// travel time (tracker G-124).
Schedule::command('orders:release-scheduled')->everyMinute()->withoutOverlapping(5);

// A payment the provider never answers for stops blocking the customer
// (audit NF-021).
Schedule::command('payments:expire-stuck')->everyFiveMinutes()->withoutOverlapping(10);
// Wallet: expire unconfirmed transfers, check the ledger adds up (docs/ops/wallet.md).
Schedule::command('wallet:chores')->everyFifteenMinutes()->withoutOverlapping(10);

// Orders paid by mobile money whose payment never came are cancelled, and
// their stock, points and discount code released (tracker RM-24).
Schedule::command('orders:expire-unpaid')->everyMinute()->withoutOverlapping(5);
// Order cards on closed phones: "running late", new estimates, missed events (docs/ops/live-updates.md).
Schedule::command('orders:refresh-live-cards')->everyMinute()->withoutOverlapping(5);

// Driver document reminders and expiry (audit G-121). Hourly, so a document
// that runs out at midnight in Kinshasa stops the driver within the hour;
// each reminder is sent once.
Schedule::command('drivers:document-expiry')->hourly()->withoutOverlapping(30);

// Proof-of-delivery photos past their retention period (feature #41).
Schedule::command('deliveries:prune-proof-photos')->dailyAt('03:30')->timezone('UTC')->withoutOverlapping(60);

// Customer-driver chat messages after 30 days (docs/ops/order-chat.md).
Schedule::command('chat:prune')->dailyAt('03:20')->timezone('UTC')->withoutOverlapping(60);

// Photos sent with a problem report, a while after the case closed.
Schedule::command('disputes:prune-photos')->dailyAt('03:35')->timezone('UTC')->withoutOverlapping(60);

// Unused checkout quotes (audit G-119).
Schedule::command('orders:prune-quotes')->dailyAt('03:15')->timezone('UTC')->withoutOverlapping(60);
// Trust and safety counts and integrity checks past their keeping time (B4).
Schedule::command('risk:prune')->dailyAt('03:25')->timezone('UTC')->withoutOverlapping(60);

// Identity document files a set time after the review decision (G-71).
Schedule::command('drivers:prune-documents')->dailyAt('03:45')->timezone('UTC')->withoutOverlapping(60);
// Restaurant papers: expiry reminders, then files past retention (close-out A5).
Schedule::command('restaurants:documents')->dailyAt('08:10')->timezone('Africa/Kinshasa')->withoutOverlapping(60);
// Consent records of deleted accounts (close-out A6), whatever deleted them.
Schedule::command('privacy:sweep-consents')->dailyAt('03:50')->timezone('UTC')->withoutOverlapping(60);

// Phone numbers and addresses still in plain text, from a container of the
// previous release during a deploy (G-71). Finds nothing on most runs.
Schedule::command('privacy:encrypt-contacts')->hourly()->withoutOverlapping(60);
/*
 * Money and support (audit G-110, G-123, G-129): weekly settlement
 * statements on Monday morning, yesterday's reconciliation each night, and
 * support cases that missed their targets flagged every few minutes.
 */
// The day and time are in config/settlements.php, which the driver app's
// "next payout" line reads too (enterprise gaps B2).
Schedule::command('settlements:generate')->weeklyOn((int) config('settlements.weekday', 1) % 7, (string) config('settlements.time', '03:00'))
    ->timezone((string) config('settlements.timezone', 'Africa/Kinshasa'))->withoutOverlapping(60);
Schedule::command('reconciliation:daily')->dailyAt('04:00')->timezone('Africa/Kinshasa')->withoutOverlapping(60);
Schedule::command('support:flag-breaches')->everyFiveMinutes()->withoutOverlapping(10);
// Admin console addresses past their end date, and stale access requests
// (docs/ops/admin-vpn.md). The check itself already ignores them.
Schedule::command('admin-network:expire')->everyFiveMinutes()->withoutOverlapping(10);
// Dead push tokens are forgotten once their window is judged (PR #50 review 2).
Schedule::command('push:settle-results')->everyFiveMinutes()->withoutOverlapping(10);
// Marketing campaigns: due sendings, quiet hours ending, automated triggers (close-out).
Schedule::command('marketing:tick')->everyMinute()->withoutOverlapping(5);
Schedule::command('marketing:triggers')->everyFiveMinutes()->withoutOverlapping(10);

// Heartbeats for the scheduler and worker health checks (audit NF-069).
Schedule::call(fn () => Cache::put('ops:heartbeat:scheduler', now()->getTimestamp(), now()->addHour()))
    ->name('ops:heartbeat')->everyMinute()->withoutOverlapping(5);
// One per named queue, so each worker's check proves its own queues are
// moving (audit NF-070).
foreach ((array) config('queue.names', ['default']) as $queue) {
    Schedule::job(new WorkerHeartbeat((string) $queue))->name("ops:worker-heartbeat:{$queue}")->everyMinute();
}
