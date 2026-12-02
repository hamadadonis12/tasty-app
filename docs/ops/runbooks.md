# Runbooks

One page per alert `ops:monitor` raises, plus the switches that exist for a
bad day. Each says what the alert means, what to check, and what to do.
After any incident that affected customers, write a short review: what
happened, how it was noticed, what fixed it, what would have caught it
sooner.

## `error_rate` — 2% or more of API requests failed with a 5xx

1. Sentry, newest issue first: is it one exception or many?
2. `GET /api/v1/health/ready` — `database`, `redis` and `dispatch_available`
   say which dependency is down.
3. If it started with a deploy, roll back to the previous image. Migrations
   are written to work with the previous code (add first, remove later), so
   a rollback does not need a database rollback.
4. If one feature is throwing, switch it off:
   `PUT /api/v1/admin/features/{name}` with `override: "off"` and a reason.

## `slow_rate` — 10% or more of requests took over a second

1. Database: `select * from pg_stat_activity where state <> 'idle' order by query_start;`
   — a long-running query or a lock queue.
2. Redis memory and latency (`redis-cli info`, `--latency`).
3. Web workers: are all PHP-FPM children busy (`pm.max_children = 24` in
   `apps/api/docker/fpm.conf`)? The server runs one `app` container; there is
   no scaling out. Raise `pm.max_children` if the server has memory to spare,
   or move to a larger server.
4. Slow queries: PostgreSQL logs every query over 500 ms
   (`tl logs postgres | grep duration`), and `pg_stat_statements` ranks them:
   `tl exec postgres psql -U tastylife -c "select calls, round(mean_exec_time) ms, query from pg_stat_statements order by total_exec_time desc limit 20"`.
5. A load spike from one source is a rate-limit question; check the
   `429` share in the access log.

## `stranded_orders` — a ready order has had nobody to carry it for 10 minutes

1. Admin console → Deliveries → awaiting dispatch. How many, which branches?
2. Is anyone online with a fresh position? Drivers → online, location age.
   No drivers is an operations problem (call drivers), not a system one.
3. `GET /api/v1/health/ready` → `dispatch_available: false` means the H3
   library is not loading; dispatch cannot run at all. Check
   `H3_LIBRARY_PATH` and `ffi.enable` on the `app` and `worker` services.
4. Is the dispatch worker running? `tl ps worker`; automatic dispatch runs
   there, on the `dispatch` queue. `tl ps worker-notifications` runs pushes
   and emails.
5. Dispatch by hand meanwhile: Admin console → the order → Dispatch.

## `failed_jobs` — a queued job failed

1. `php artisan queue:failed` — which job, which exception.
2. `SendOtpSms` failing: the SMS provider is refusing (credentials, balance,
   sender ID). Customers cannot sign in; this is urgent.
3. `SendPushNotification` failing: FCM credentials or quota. Not urgent —
   the apps still update over the realtime feed. Consider switching
   `push-notifications` off while it is fixed.
4. `DispatchReadyOrder` failing: see `stranded_orders`.
5. Once fixed: `php artisan queue:retry all`.

## Switches

| Situation | Switch |
|---|---|
| A feature is broken | `PUT /admin/features/{name}` `override: off` |
| Signup abuse | `driver-self-signup` off; customer OTP limits are in `config/otp.php` |
| A payment provider is misbehaving | `mobile-money-payments` off. There is no cash-on-delivery fallback in this build: ordering continues, but nobody can pay by mobile money until it is back on |
| Stop everything for maintenance | `php artisan down --secret=<token>`; clients get `503 MAINTENANCE` |
