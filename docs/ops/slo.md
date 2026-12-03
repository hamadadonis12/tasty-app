# Service targets (audit G-67)

What TastyLife promises itself about being up, being fast and not losing
data, how each promise is measured, and what happens when one is missed.
These are internal targets, not contract terms. Review them every quarter
against what the dashboards show.

## The targets

| What | Target | Measured by | Allows, per 30 days |
|---|---|---|---|
| **Ordering works** - the API answers customers, drivers and restaurants without a server error | 99.5% of requests | `tastylife_http_server_errors` / `tastylife_http_requests` (Grafana "TastyLife - System"), plus the external uptime check | About 3 h 36 min of full outage, or the same share of failed requests |
| **The API is fast** | 9 out of 10 requests answered within 500 ms; 99 out of 100 within 2 s | `tastylife_http_slow_requests` (requests over 1 s, the API's own threshold) and the k6 script in `scripts/load/` before big releases | - |
| **Drivers get offers on time** | A ready order is offered to a driver within 60 s, every time a driver is online | `tastylife_queue_oldest_wait_seconds{queue="dispatch"}`; `StrandedOrders` alert | - |
| **Sign-in codes arrive** | Sent within 60 s | `tastylife_queue_oldest_wait_seconds{queue="sms"}` | - |
| **Admin and restaurant portals** | 99.0% available | External uptime check on both sign-in pages | About 7 h 12 min |
| **Push notifications** | Sent within 2 min | Kafka lag of `push-notifications` (`PushNotificationsBehind`) | - |

"Available" counts from the outside: the uptime checker's view, not the
server's own. A planned maintenance window announced 48 hours ahead to
restaurants does not count against the target.

## Recovery targets

| | Target today | What sets it | How to improve it |
|---|---|---|---|
| **RPO** - how much data may be lost | **24 hours** of orders in the worst case (the server and its disk lost between two nightly backups); **0** for a code or configuration mistake (rollback keeps the data) | The nightly `pg_dump` in `deploy/backup.sh`, copied off the server encrypted | Continuous WAL archiving (pgBackRest or WAL-G to the same bucket) brings it to about 5 minutes. Do this before real volume - see "Next steps" in [disaster-recovery.md](disaster-recovery.md) |
| **RTO** - how long until the service is back | **30 minutes** for a bad release (automatic rollback takes about 2 minutes); **4 hours** for a lost server (new VPS, playbook, restore) | `deploy/release.sh` auto-rollback; the disaster-recovery runbook | A warm standby server, restored nightly, cuts a lost server to about 30 minutes |

The off-site restore drill (`deploy/offsite-drill.sh`, monthly) is what
proves the 4-hour figure; write the time it actually took in the drill log
at the end of [disaster-recovery.md](disaster-recovery.md).

## When a target is missed: the error budget

Each target leaves a small allowance of failure (the right-hand column
above). While a month's allowance is not used up, ship as usual. When it is:

1. New features wait; the next releases are fixes for what used it up.
2. The incident review ([incident-response.md](incident-response.md)) names
   the change that would have prevented it, and it is scheduled.
3. Releases happen in working hours only, with someone watching the
   dashboards for 30 minutes after each.

## External uptime check (recommended)

The server cannot report its own death. Set up an outside checker - Better
Stack, UptimeRobot or Pingdom; all have free tiers - with:

| Check | URL | Every | Alert after |
|---|---|---|---|
| API ready | `https://<API_HOST>/api/v1/health/ready` (expects `200` and `"status"`) | 1 min | 2 failures |
| Restaurant portal | `https://<RESTAURANT_HOST>/login` | 1 min | 2 failures |
| Admin console | `https://<ADMIN_HOST>/login` (from an allowed address, or check for the 403) | 5 min | 2 failures |
| TLS certificate | the three host names | daily | 14 days before expiry |

Point its alerts at the same on-call phone as Alertmanager's
`ALERT_WEBHOOK_URL`. Its monthly report is the "Ordering works" figure above.
