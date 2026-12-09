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
| A payment provider is misbehaving | `mobile-money-payments` off. Checkout then offers cash only and refuses new mobile-money orders; orders already waiting for a payment expire as usual (`orders:expire-unpaid`) |
| Stop everything for maintenance | `php artisan down --secret=<token>`; clients get `503 MAINTENANCE` |

## Domain events are waiting (`outbox:status` fails)

The outbox-relay container's health check runs `php artisan outbox:status`,
which fails when an event has waited more than 5 minutes or one was set
aside as dead (audit G-87). Nothing is lost meanwhile: events stay in
`outbox_messages` until Kafka confirms them.

1. `tl logs outbox-relay` - is it running, and what does it say? "Another
   relay is publishing" means a second copy is on standby, which is fine.
2. Is Kafka healthy (`tl ps kafka`)? While it is down the relay's circuit
   breaker pauses publishing for 30 s at a time without using up attempts.
3. Dead events: `select event_id, type, attempts, last_error from
   outbox_messages where status = 'dead'`. Typical causes: a topic that does
   not exist (`tl up kafka-topics`), a message over the broker's size limit.
   Fix the cause, then `php artisan outbox:retry` (all) or
   `php artisan outbox:retry <event_id>`.

## A circuit breaker opened

The log says "Circuit breaker opened" with the service (`sms`, `fcm`,
`realtime`, `kafka`). Calls to it are refused for 30-60 s, then one is let
through to test it (config/resilience.php, audit G-96). Queued jobs retry by
themselves; realtime clients poll meanwhile. Look at the provider's status,
not at the API. "Circuit breaker closed" says it is answering again.

## Read replica

Reports, dashboards and the admin lists read `DB_READ_HOST` when it is set
(audit G-81); live screens and every write use the main database. To attach a
replica on the same server:

1. On the primary: `create role replicator with replication login password
   '<REPLICATION_PASSWORD>';` and allow it in `pg_hba.conf`
   (`host replication replicator samenet scram-sha-256`), then reload.
2. Uncomment `postgres-replica` (and its volume) in deploy/compose.yml, set
   `REPLICATION_PASSWORD` and `DB_READ_HOST=postgres-replica` in deploy/.env.
3. `tl up -d postgres-replica`, then redeploy the API containers.

If the replica falls behind or stops, unset `DB_READ_HOST` and redeploy:
everything reads the main database again.


## Push results: "the sender delivers nearly nothing" (critical log)

`push:settle-results` (every five minutes) forgets push tokens reported
dead only after judging each ten-minute window per sender (`fcm`, `hms`).
A window where 2% or less was delivered and at least half came back
"unregistered" makes the sender suspect: every token is kept, the log says
"Push results: nearly nothing was delivered…", and no token of that sender
is forgotten until a window with normal results (PR #50 review 2).

1. Check the push service's credentials (`FCM_CREDENTIALS`: the right
   Firebase project?) and its logs for `sender_id_mismatch` failures.
2. Once fixed, nothing else is needed: the next normal window clears the
   suspect state, and tokens that really are dead are reported again on the
   next send and forgotten then.
3. Thresholds: `PUSH_RESULTS_WINDOW_SECONDS`, `PUSH_RESULTS_MIN_RESULTS`,
   `PUSH_RESULTS_SUSPECT_DELIVERED_SHARE` (config/push.php).

## Cash from before the cash fixes (one-off, after deploying PR #50)

Two things were not recorded before the cash fixes (review F1, F4), and the
deploy does not invent them:

- **Drivers' cash.** The cash ledger starts empty. Cash drivers collected
  before the deploy is on the orders (`cash_collected_*`) but not on the
  ledger, so it is neither shown nor taken off statements.
- **Restaurant statements already issued** may include cash pickups that
  were paid out as if TastyLife held the money: the restaurant was paid
  food it had already been paid for at the counter.

Both are corrected with one command. It only reports unless `--apply` is
given, and running it twice records nothing twice.

1. Decide from when drivers' cash is still outstanding: the last date on
   which every driver's cash was counted and settled by hand. Cash before
   it must not be backfilled, or it is deducted a second time.
2. Look first:
   `php artisan settlements:cash-catch-up --driver-cash-since=YYYY-MM-DD --correct-pickups`
   It prints how many collections and pickup corrections it would record,
   and their total in minor units (centimes).
3. Check a few against finance's own records, then run it again with
   `--apply`.
4. Driver cash appears on each driver's page (Drivers > driver > "Cash held
   for TastyLife") and is taken off their next statements. Each pickup
   correction is a `cash_pickup_correction` adjustment (minus the cash the
   restaurant took), taken off the restaurant's next statement; if that
   leaves it negative, the balance is carried forward again.
5. If a restaurant statement concerned is still unpaid, you may instead
   hold it and let the next statement absorb the correction; the
   correction is on the record either way (Finance > adjustments).
