# Incident response (audit G-75)

How the team notices, handles and learns from things going wrong. Written for
a small team: one person on call at a time, one backup.

## Severity

| Level | Means | Examples | Response | Who is told |
|---|---|---|---|---|
| **SEV1** | People cannot order, cook or deliver **now**, or personal data may have leaked | API down, database down, no driver offers going out, payments all failing, a breach | Acknowledge within **15 min**, any hour. Work on it until fixed | Restaurants by WhatsApp/SMS within 30 min; owner at once |
| **SEV2** | Degraded or at risk: slow, a part failing, a backup missing | Slow responses, notifications late, failed jobs, disk 85% full, last backup over 26 h old | Acknowledge within **1 h** in working hours (08:00-20:00 Kinshasa); fix the same day | Team channel |
| **SEV3** | Needs attention this week | Slow deliveries trend, monitoring blind spot | Ticket; next working day | Team channel |

Alerts carry their severity (`severity` label, set in
`deploy/monitoring/prometheus/alerts.yml`); Alertmanager repeats a SEV1
every 30 minutes until it clears.

## On call and escalation

- **Rota**: one person on call per week, Monday 09:00 to Monday 09:00, with a
  named backup. Kept in the team calendar; swaps are announced in the team
  channel.
- **Paging**: Alertmanager sends to `ALERT_WEBHOOK_URL` - an on-call service
  (Better Stack, PagerDuty or Opsgenie) that phones the person on call - plus
  Slack and email. The external uptime checker ([slo.md](slo.md)) pages the
  same way.
- **Escalation path**:
  1. On call - 15 min to acknowledge a SEV1.
  2. Not acknowledged in 15 min, or not fixed in 1 hour: the **backup**.
  3. Not fixed in 2 hours, data loss or a breach suspected, or money at
     stake: the **owner / technical lead**, who decides on communication,
     and on calling the hosting provider or payment provider.
  4. A personal-data breach: the owner decides within 24 hours whether the
     authorities and the people affected must be told
     ([data-protection.md](data-protection.md)).
- **Access the on-call person needs**: SSH to the servers (Ansible
  `tastylife_admins`), Grafana through the tunnel, the password manager
  items "TastyLife production settings" and "TastyLife backup key", the
  hosting provider's console, and the DNS provider.

## During an incident

1. **Acknowledge** the page, and say in the team channel: "I'm on it: <alert>".
2. **Open an incident note** (a thread in the channel is enough): times,
   what was seen, what was done. It becomes the postmortem's timeline.
3. **Stop the bleeding before finding the cause**: roll back a release
   (`deploy/rollback.sh`), switch a feature off (admin console > Features),
   turn on maintenance, block an abusive address (`BLOCKED_IPS`,
   `deploy/caddy/blocklist.caddy`, then `deploy/tl exec caddy caddy reload
   --config /etc/caddy/Caddyfile`).
4. **Tell people** for a SEV1: restaurants first (they have customers in
   front of them), then drivers (in the driver WhatsApp group).
5. **Resolve**: the alert clears and the dashboards are normal for 15 min.
6. **Postmortem** within 3 working days for every SEV1 and any SEV2 that
   repeats. Template below.

Useful everywhere:

```bash
deploy/tl ps                                   # what is unhealthy
deploy/tl logs --tail=200 app worker           # recent errors
deploy/tl exec app php artisan ops:monitor     # the API's own checks, now
cat deploy/.state/production/history | tail    # recent releases
```

Logs of the last 31 days: Grafana > Explore > Loki, `{service="app"}`.

## Runbooks, one per alert

Each alert's `runbook` link points to its section here.

### ApiDown

Prometheus cannot read the API's metrics: usually the API is down.
1. `deploy/tl ps` - is `app` or `web` unhealthy or restarting?
2. `deploy/tl logs --tail=100 app web` - a crash at start (bad setting,
   `ops:check-origins`, `dispatch:check` failing)?
3. If it began after a release: `deploy/rollback.sh`.
4. Database or Redis down? See those runbooks.
5. Out of memory or disk? `free -h`, `df -h`.

### HighErrorRate

2% or more requests fail with a 5xx. See also [runbooks.md](runbooks.md).
1. Sentry (if configured) or `deploy/tl logs app | grep '"level":"error"'`:
   one exception repeated?
2. After a release: roll back.
3. A provider failing (payments, SMS): switch it off in Features or
   settings; customers see a clear message instead of an error.

### SlowResponses

10% or more requests take over a second.
1. Grafana "System": CPU, memory, database connections.
2. Slow queries: `deploy/tl exec postgres psql -U tastylife -c "select calls,
   round(mean_exec_time) ms, query from pg_stat_statements order by
   total_exec_time desc limit 10"`.
3. One client hammering? Caddy logs by IP; block it.

### DatabaseDown

1. `deploy/tl ps postgres`, `deploy/tl logs --tail=100 postgres`.
2. Disk full is the usual cause: `df -h` - see DiskFillingUp.
3. Restart: `deploy/tl up -d postgres`. Corruption: restore
   ([disaster-recovery.md](disaster-recovery.md)).

### RedisDown

Queues, sign-ins and live updates stop. `deploy/tl logs redis`;
`deploy/tl up -d redis`. Jobs in Redis survive restarts (append-only file).

### MonitoringTargetDown

An exporter is down; the alerts that depend on it are blind.
`deploy/tl ps` for the exporter; `deploy/tl up -d <exporter>`.

### StrandedOrders

A ready order has had no driver for 10 minutes. See
[runbooks.md](runbooks.md).
1. Are drivers online? Business dashboard, "Drivers online".
2. Is the `dispatch` queue moving (QueueBacklog)?
3. Dispatch it by hand in the admin console, and call the restaurant.

### QueueBacklog

Jobs wait too long on a queue. `dispatch`/`sms`: drivers miss offers,
people miss sign-in codes (SEV1).
1. `deploy/tl ps worker worker-notifications` - unhealthy?
2. `deploy/tl logs --tail=100 worker` - stuck on a slow provider?
3. `deploy/tl restart worker` (it finishes the job in hand first).
4. More load than one worker can carry: `deploy/tl up -d --no-recreate
   --scale worker=2 worker`.

### FailedJobs

`deploy/tl exec app php artisan queue:failed` - the exception; fix the cause,
then `queue:retry <id>`. See [runbooks.md](runbooks.md).

### PushNotificationsBehind

1. `deploy/tl logs --tail=100 push-notifications` - Firebase or Huawei
   refusing (expired key)?
2. Lag detail: the command in `deploy/README.md`, "Push notifications".
3. Rotate the provider key if refused ([secrets.md](secrets.md)).

### OutboxBehind

Domain events are not reaching Kafka: the outbox relay is stopped, stuck or
cannot reach the broker. Nothing is lost; events wait in `outbox_messages`.
Follow [runbooks.md](runbooks.md#domain-events-are-waiting-outboxstatus-fails):
on Kubernetes the relay's liveness probe restarts it after 3 failed checks
(`kubectl logs deploy/<release>-outbox-relay`); with compose,
`deploy/tl logs --tail=100 outbox-relay`.

### OutboxDeadEvents

An event failed too many times and was set aside. Restarting the relay does
not bring it back. Find the cause (same runbook, step 3), then
`php artisan outbox:retry`.

### NoOrders

No order for an hour during opening hours. Ordering may be broken in a way
errors do not show (a menu all hidden, payments refusing, the app's
version gate). Place a test order on the live app; check Features; check the
customer app's minimum version (`CUSTOMER_APP_MINIMUM_VERSION`).

### PaymentFailures

20% or more of payments fail. Check the payment provider's status page and
`deploy/tl logs app | grep -i payment`. If the provider is down, tell
restaurants; cash orders still work.

### SlowDeliveries

Average order-to-door over an hour. An operations matter more than a
technical one: too few drivers online for the orders. Tell the operations
lead.

### DiskFillingUp

1. `df -h`, `du -sh /var/lib/docker /var/backups/tastylife`.
2. `docker image prune -af --filter until=168h`; old backups past 14 days.
3. Logs: Loki keeps 31 days; `docker system df`.
4. Then add disk at the provider.

### MemoryPressure

`docker stats --no-stream` - which container. Lower `PG_SHARED_BUFFERS` or
`REDIS_MAXMEMORY`, or move to a bigger VPS.

### RedisMemoryHigh

See `deploy/README.md`, "Database and Redis settings": at its cap Redis
refuses new jobs. Find what grew (`deploy/tl exec redis redis-cli -a
"$REDIS_PASSWORD" --bigkeys`), then raise `REDIS_MAXMEMORY`.

### DatabaseConnectionsHigh

Too many PHP processes or a leak. `deploy/tl exec postgres psql -U tastylife
-c "select usename, state, count(*) from pg_stat_activity group by 1,2"`.

### BackupMissing

1. `tail -50 /var/log/tastylife-backup.log`.
2. `cat /var/backups/tastylife/LAST_FAILURE` or `LAST_OFFSITE_FAILURE`.
3. Run it by hand: `TASTYLIFE_ENV=production /opt/tastylife/deploy/backup.sh`.
4. Off-site failing: bucket key expired or bucket full.

### Deploy failures

`deploy/release.sh` rolled back by itself and said why. The failed release's
images are kept: `deploy/tl logs <service>` with `IMAGE_TAG=<failed tag>` is
gone, but the release output names the container that failed and printed
its last lines. Fix forward with a new release.

## Postmortem template

Copy into `docs/ops/postmortems/YYYY-MM-DD-<short-name>.md`. Blameless: the
question is what let it happen, not who.

```markdown
# <Title> - <date>

Severity: SEV1/2/3 · Duration: <start> to <end> (Kinshasa time) · Author: <name>

## Summary
Two or three sentences a restaurant owner would understand.

## Impact
Who noticed what: orders lost or delayed (how many), restaurants affected,
drivers affected, money involved, personal data involved (yes/no).

## Timeline
| Time | What happened / what was done |
|---|---|

## Cause
What happened, and why it was possible.

## What went well / what went badly
- Detection: how did we find out, and how long after it started?
- Response:

## Actions
| Action | Owner | Due | Ticket |
|---|---|---|---|
Prevent it, detect it sooner, recover faster.
```
