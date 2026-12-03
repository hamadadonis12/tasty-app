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

## Not done here

No Sentry project, Slack webhook or Prometheus server exists for this
project yet, so none of these has been seen receiving a real alert. Each is
configuration only: set the variable and the code above starts sending.

## Load testing

`scripts/load/browse-and-poll.js` (k6) exercises guest browsing
(serviceability, restaurants, menus) and driver polling (events, offers)
with latency thresholds. Run it against a staging API seeded with
`DemoSeeder`, never production, with `RATE_LIMIT_API_PER_MINUTE` and
`RATE_LIMIT_DISCOVERY_PER_MINUTE` raised on the target — a load generator is
one IP. It has been run only against a local development server, which says
the script works, not what production can carry.
