# Monitoring and alerts

## What is collected

| Signal | Where it comes from |
|---|---|
| API requests, 5xx responses, slow responses (≥ `MONITORING_SLOW_REQUEST_MS`, default 1000 ms) | `RecordRequestMetrics` middleware, per-minute counters in the cache (Redis) |
| Stranded orders: ready, nobody carrying or offered, for over 10 minutes | The same query as the admin "awaiting dispatch" queue |
| Failed queued jobs | `failed_jobs` |
| Jobs waiting on each queue (`dispatch`, `sms`, `notifications`, `default`), held back, running, and how long the oldest has waited | The queue itself (Redis on the server), per queue |
| Worker heartbeats, per queue | A heartbeat job sent to each queue every minute |
| Redis memory against its cap | `INFO memory` |
| Slow database queries (over 500 ms) and per-query totals | PostgreSQL's log and `pg_stat_statements` (on the server only) |
| Unhandled exceptions | Sentry, when `SENTRY_LARAVEL_DSN` is set |

## Alerts

`php artisan ops:monitor` runs every minute from the scheduler and raises an
alert when, over the last five minutes:

- at least 2% of requests failed with a 5xx (once there are 50 or more requests),
- at least 10% of requests were slow (same minimum),
- any ready order has been stranded for 10 minutes,
- any queued job failed,
- 100 or more jobs are waiting on one queue, or the oldest has waited longer
  than its limit: 60 seconds for `dispatch` and `sms` (driver offers and
  sign-in codes), 300 for `notifications` and `default`,
- no worker has taken a job from a queue for 10 minutes,
- a queue cannot be read (Redis down),
- Redis is using 80% or more of its memory cap (at the cap it refuses new
  jobs and sessions rather than drop them),
- the newest backup is missing, failed or older than 26 hours.

Each alert says what the people waiting see - for example "Customers and
drivers are not getting their sign-in codes" for the `sms` queue.

Per order (staging report R1, P3, bug 6), `php artisan deliveries:escalate`
runs every minute and hands to operations, once per delivery:

- a ready order no driver has taken for 5 minutes
  (`DISPATCH_NO_DRIVER_ALERT_MINUTES`),
- a delivery with no step for 30 minutes (`DISPATCH_STUCK_ALERT_MINUTES`).
  If the driver has not collected the food and their app has gone silent,
  the order goes back to dispatch by itself instead; with the food in a bag
  only a person decides (call the driver, "Mark delivered", or cancel).

Each shows in the admin console (overview "Handed to operations",
Deliveries > "Needs help") and goes to the alerts channel below.
`drivers:offline-when-silent` (every minute) sets a silent driver offline
after 10 minutes, or after an hour when they hold a delivery
(`DISPATCH_OFFLINE_AFTER_SILENT_WITH_DELIVERY_MINUTES`). On staging no
alert reached anyone: set `LOG_SLACK_WEBHOOK_URL` there too.

Alerts go to the `alerts` log channel — `storage/logs/alerts-*.log` always,
and Slack when `LOG_SLACK_WEBHOOK_URL` is set — and to Sentry when it is
configured. The same alert is repeated at most every 15 minutes while the
condition lasts. Thresholds are in `config/monitoring.php` and can be set
from the environment.

## Scraping

With `METRICS_TOKEN` set, `GET /api/v1/system/metrics` answers in Prometheus
text format to `Authorization: Bearer <token>`. Without a token it answers
404, so an unconfigured deployment does not publish its traffic.

Besides the request, order and failed-job figures it publishes, per queue,
`tastylife_queue_waiting`, `tastylife_queue_delayed`,
`tastylife_queue_running` and `tastylife_queue_oldest_wait_seconds`
(labelled `queue="sms"` and so on), and `tastylife_redis_memory_used_bytes`
and `tastylife_redis_memory_max_bytes`.

## Queues and workers

Each kind of job has its own queue (`config/queue.php`), and the server runs
two workers so slow outside services cannot hold up urgent work:

| Worker | Queues, in order | Carries |
|---|---|---|
| `worker` | `dispatch`, `sms`, `default` | Finding drivers for ready orders, sign-in codes |
| `worker-notifications` | `notifications`, `default` | Push messages, emails |

Each worker's health check asks whether its own queues' heartbeats are
recent: `php artisan ops:service-check worker --queue=dispatch --queue=sms`.

## Prometheus, Grafana, Alertmanager and logs (audits G-59, G-74, RM-35, RM-34)

The API's own `ops:monitor` above works with nothing else installed. The
`monitoring` profile adds the full stack on the same server
(`deploy/compose.monitoring.yml`):

| Part | Does |
|---|---|
| Prometheus | Reads every 30 s, keeps 30 days (`PROMETHEUS_RETENTION`): the API's `/api/v1/system/metrics` (with `METRICS_TOKEN`), the server (node-exporter), PostgreSQL (postgres-exporter), Redis, Kafka consumer lag, and the backup results |
| Business figures | postgres-exporter's queries (`deploy/monitoring/postgres-exporter/queries.yml`), with a monitoring account that can read only `orders`, `deliveries`, `payments` and `drivers`: orders per hour, deliveries, cancellations, average minutes from order to door and the time within which 9 in 10 arrive, pickup time, payments started and failed, drivers online, deliveries under way |
| Alert rules | `deploy/monitoring/prometheus/alerts.yml`: each with a severity and a runbook section in [incident-response.md](incident-response.md); unit-tested in CI |
| Alertmanager | Sends to an on-call webhook, Slack and/or email (`ALERT_*` settings); repeats SEV1 every 30 min |
| Grafana | Two dashboards kept in git: **TastyLife - Business** and **TastyLife - System** (traffic, failures, speed, queues, server, database, Redis, Kafka, backups, error logs). On `127.0.0.1:3001` only: `ssh -L 3001:127.0.0.1:3001 <server>`, then http://localhost:3001, user `admin`, password `GRAFANA_ADMIN_PASSWORD` |
| Loki + Alloy | Every container's output, kept **31 days**, searchable in Grafana (Explore > Loki, e.g. `{service="worker"}`) |

Turn it on: in the settings, `COMPOSE_PROFILES=monitoring`, a
`METRICS_TOKEN`, at least one alert receiver, then `deploy/release.sh`. The
release creates the monitoring database account and the Grafana password.
Memory: about 700 MB more; on a 4 GB server, keep it, but watch
`MemoryPressure`.

The API's `ops:monitor` keeps running beside it: it covers the same ground
through the log and Slack, and still works if Prometheus is down.

External uptime check: see [slo.md](slo.md). Sentry projects for the API
(`SENTRY_LARAVEL_DSN`) and the phone apps ([mobile-release.md](mobile-release.md))
are configuration only.

## Following one request end to end (tracker G-73)

Every call from the two portals to the API carries a W3C `traceparent`
header (`apps/owner/src/lib/trace.ts`, `apps/admin/src/lib/trace.ts`) and
Caddy's `X-Request-Id`. One portal page or action is one trace; each API
call in it is a step of its own. The API continues that trace
(`App\Support\Tracing\Trace`): the trace id is on every log line, goes with
queued jobs, and is put on Kafka messages, where the push service picks it
up, adds its own step and puts it on the delivery results the API reads
back. Search the logs for one `trace_id` to see the whole path.

Sentry performance tracing shows the same trace as a timeline:

| Setting | Where | Default |
| --- | --- | --- |
| `SENTRY_TRACES_SAMPLE_RATE` | `deploy/.env` (API and push service) | `0.1` in production: one request in ten recorded. `0` turns it off |
| `SENTRY_LARAVEL_DSN`, `SENTRY_DSN` | `deploy/.env` | Empty: nothing is sent, whatever the rate |

The API's Sentry transaction takes the portal's trace id (Sentry itself only
reads its own `sentry-trace` header, so the API applies the W3C one), and the
push service records one transaction per notification in that trace, only
when the API's request was recorded - so a trace is either whole or absent.
The portals have no Sentry of their own; their trace ids appear as the
caller in the API's transactions. The phone apps do not send `traceparent`
yet: their requests start a trace at the API.

## Load testing

`scripts/load/browse-and-poll.js` (k6) exercises guest browsing
(serviceability, restaurants, menus) and driver polling (events, offers)
with latency thresholds. Run it against a staging API seeded with
`DemoSeeder`, never production, with `RATE_LIMIT_API_PER_MINUTE` and
`RATE_LIMIT_DISCOVERY_PER_MINUTE` raised on the target — a load generator is
one IP. It has been run only against a local development server, which says
the script works, not what production can carry.
