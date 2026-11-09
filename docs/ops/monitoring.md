# Monitoring and alerts

## What is collected

| Signal | Where it comes from |
|---|---|
| API requests, 5xx responses, slow responses (≥ `MONITORING_SLOW_REQUEST_MS`, default 1000 ms) | `RecordRequestMetrics` middleware, per-minute counters in the cache (Redis) |
| Stranded orders: ready, nobody carrying or offered, for over 10 minutes | The same query as the admin "awaiting dispatch" queue |
| Failed queued jobs | `failed_jobs` |
| Unhandled exceptions | Sentry, when `SENTRY_LARAVEL_DSN` is set |

## Alerts

`php artisan ops:monitor` runs every minute from the scheduler and raises an
alert when, over the last five minutes:

- at least 2% of requests failed with a 5xx (once there are 50 or more requests),
- at least 10% of requests were slow (same minimum),
- any ready order has been stranded for 10 minutes,
- any queued job failed.

Alerts go to the `alerts` log channel — `storage/logs/alerts-*.log` always,
and Slack when `LOG_SLACK_WEBHOOK_URL` is set — and to Sentry when it is
configured. The same alert is repeated at most every 15 minutes while the
condition lasts. Thresholds are in `config/monitoring.php` and can be set
from the environment.

## Scraping

With `METRICS_TOKEN` set, `GET /api/v1/system/metrics` answers in Prometheus
text format to `Authorization: Bearer <token>`. Without a token it answers
404, so an unconfigured deployment does not publish its traffic.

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
