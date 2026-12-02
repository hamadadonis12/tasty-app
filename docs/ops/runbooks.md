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
3. Web workers: are all PHP-FPM children busy? Scale the `app` service out.
4. A load spike from one source is a rate-limit question; check the
   `429` share in the access log.

## `stranded_orders` — a ready order has had nobody to carry it for 10 minutes

1. Admin console → Deliveries → awaiting dispatch. How many, which branches?
2. Is anyone online with a fresh position? Drivers → online, location age.
   No drivers is an operations problem (call drivers), not a system one.
3. `GET /api/v1/health/ready` → `dispatch_available: false` means the H3
   library is not loading; dispatch cannot run at all. Check
   `H3_LIBRARY_PATH` and `ffi.enable` on the `app` and `worker` services.
4. Is the queue worker running? `docker compose ps worker`; automatic
   dispatch runs there.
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
| A payment provider is misbehaving | `mobile-money-payments` off — customers pay the driver in cash |
| Stop everything for maintenance | `php artisan down --secret=<token>`; clients get `503 MAINTENANCE` |
