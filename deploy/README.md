# Running TastyLife on the server

One Ubuntu VPS runs everything with Docker. Only Caddy is reachable from the
internet (ports 80 and 443); it gets HTTPS certificates by itself.

| Address (set in `deploy/.env`) | What |
|---|---|
| `https://$ADMIN_HOST` | TastyLife Admin |
| `https://$RESTAURANT_HOST` | TastyLife Restaurant Portal |
| `https://$API_HOST` | Backend API (for the customer and driver apps) |

The real host names and the server's address are kept in the server's
`deploy/.env` and the team's password manager, not in this repository. Point
each name's DNS `A` record at the server, set the three `*_HOST` lines in
`deploy/.env`, and run the update below.

## Files

| File | Purpose |
|---|---|
| `deploy/compose.yml` | Every service: PostgreSQL, Redis, Kafka, API, two queue workers, scheduler, realtime, push service, both portals, Caddy |
| `deploy/compose.monitoring.yml` | Prometheus, Alertmanager, Grafana, exporters, Loki - on with `COMPOSE_PROFILES=monitoring` ([monitoring](../docs/ops/monitoring.md)) |
| `deploy/compose.staging.yml` | What staging adds: demo data, smaller database ([staging](../docs/ops/staging.md)) |
| `deploy/tl` | `docker compose` with the right files and settings: `deploy/tl ps` |
| `deploy/release.sh`, `deploy/rollback.sh`, `deploy/lib.sh` | Releases without downtime, with automatic rollback ([deploys](../docs/ops/deploys.md)) |
| `deploy/backup.sh`, `deploy/offsite.sh`, `deploy/offsite-drill.sh` | Nightly backup, encrypted copy off the server, restore drill ([disaster recovery](../docs/ops/disaster-recovery.md)) |
| `deploy/restore.sh` | Restores a backup safely (see [Restore](#restore)) |
| `deploy/Caddyfile`, `deploy/caddy/`, `deploy/caddy.Dockerfile` | HTTPS, routing, rate limits, block list, security headers ([gateway](../docs/ops/gateway.md)) |
| `deploy/vpn/` | The admin VPN (WireGuard), on with `COMPOSE_PROFILES=vpn`; `add-user.sh` and `remove-user.sh` give and take a device's access ([admin VPN](../docs/ops/admin-vpn.md)) |
| `deploy/portal.Dockerfile`, `deploy/push.Dockerfile` | Portal and push service images |
| `deploy/ansible/` | Turns a fresh Ubuntu VPS into a TastyLife server ([server setup](../docs/ops/server-setup.md)) |
| `deploy/helm/tastylife` | The same services on Kubernetes, for later ([kubernetes](../docs/ops/kubernetes.md)) |
| `deploy/ci-release.sh` | The only command the staging deploy key may run |
| `deploy/tests/` | Checks CI runs on all of the above |
| `deploy/.env` (or `.env.sops`) | Settings and secrets. **Only on the server**, mode 600, never in git ([secrets](../docs/ops/secrets.md)) |

Operations documents: [service targets](../docs/ops/slo.md),
[incidents and on-call](../docs/ops/incident-response.md),
[personal data](../docs/ops/data-protection.md),
[CI](../docs/ops/ci.md), [security scans](../docs/ops/security-scanning.md),
[phone app releases](../docs/ops/mobile-release.md),
[production cut-over](../docs/ops/production-cutover.md).

## Update the server with new code

From the repository root on your Mac:

```bash
rsync -az --delete \
  --exclude node_modules --exclude vendor --exclude .next --exclude .git \
  --exclude .gstack --exclude .claude \
  --exclude apps/customer --exclude apps/driver \
  --exclude packages/design-tokens --exclude 'apps/api/storage/logs/*' \
  --exclude 'apps/api/storage/framework/*/*' \
  --exclude apps/api/.env --exclude deploy/.env --exclude '*.tsbuildinfo' \
  --exclude deploy/secrets --exclude deploy/.state \
  --exclude 'deploy/caddy/sites/*.caddy' --exclude 'deploy/Caddyfile.bak-*' \
  --rsync-path="sudo rsync" \
  ./ tastylife-vps:/opt/tastylife/

# The excludes on the last lines keep the server-only files: --delete removes
# everything else the Mac does not have. deploy/secrets holds the Firebase key,
# deploy/.state the release history rollback.sh needs, deploy/caddy/sites the
# other sites on this server (docs/ops/production-cutover.md).

# Files on the Mac are private to your user; the containers run as another
# user and must be able to read them. (macOS rsync has no --chmod.)
ssh tastylife-vps 'cd /opt/tastylife && sudo find . -path ./deploy/.env -prune -o -path ./deploy/secrets -prune -o -type d -exec chmod 755 {} + -o -type f -exec chmod go+r {} +'

# Build and start a named release (the previous one is kept for rollback).
ssh tastylife-vps 'cd /opt/tastylife && sudo deploy/release.sh 2026-12-02-pr4'
```

Or, with `IMAGE_PREFIX=ghcr.io/<owner>/` in the settings, tag the commit
(`git tag v1.4.0 && git push origin v1.4.0`), wait for the Images workflow,
and run `sudo deploy/release.sh v1.4.0`: the server pulls what CI built.

Migrations run first, with the old release still serving; then each service
is replaced one at a time behind its health check, and the release rolls
itself back if anything is unhealthy ([deploys](../docs/ops/deploys.md) -
read the expand/contract rules before writing a migration).
`https://<API_HOST>/api/v1/health` shows which release is live (`version`).

### Roll back a bad release

```bash
ssh tastylife-vps 'cd /opt/tastylife && deploy/rollback.sh'          # the release before
ssh tastylife-vps 'cd /opt/tastylife && deploy/rollback.sh <name>'   # a named one
```

Only the code goes back; database changes stay. Migrations that would delete
records refuse to roll back on their own.

### Health checks

Every service has one: `tl ps` shows `unhealthy` for a worker that stopped
handling jobs, a scheduler that stopped running, Reverb not listening, or a
portal not answering. Each worker checks its own queues: `worker` takes
driver offers and sign-in codes (`dispatch`, `sms`), `worker-notifications`
takes pushes and emails, so a slow push service cannot delay a code.
`ops:monitor` (every minute) also alerts when jobs pile up or wait too long on
a queue, a queue's worker is stuck, Redis nears its memory cap, or the last
backup failed or is more than 26 hours old. See
[docs/ops/monitoring.md](../docs/ops/monitoring.md).

### Database and Redis settings

PostgreSQL logs every query slower than 500 ms (`PG_SLOW_QUERY_MS`) and keeps
per-query totals in `pg_stat_statements`. Redis has a memory cap
(`REDIS_MAXMEMORY`, 512 MB) and refuses new writes at the cap rather than
evicting anything: it holds the queue, sessions and locks as well as the
cache, and evicting a queued sign-in code or the lock that stops an order
being dispatched twice would fail silently.

## Database accounts

Two accounts, on purpose (audits G-70, N-02):

- `tastylife` owns the tables. Only the `migrate` step uses it, to change the
  schema.
- `tastylife_app` is what the running app, worker, scheduler and live-update
  server use. It can read and write rows, but owns no table, so it cannot
  switch off the audit log's protection or change the schema.

`deploy/release.sh` creates the second account's password (`APP_DB_PASSWORD`
in `deploy/.env`) the first time it runs, and the `migrate` step creates or
updates the account on every deploy.

## Everyday commands (on the server)

```bash
# `tl` is set up for everyone by the Ansible playbook; it is deploy/tl.

tl ps                      # what is running and healthy
tl logs -f app worker      # follow the API and the dispatch/SMS worker
tl restart owner admin     # restart both portals
```

## Demo data - never on the live server

Demo accounts share one password and include administrators, so they are a
way in for anyone who has read these docs (audits G-139, N-05). The demo
seeder refuses to run against a server with an `https://` address, and has no
default password.

Use a laptop or a staging server for demos. On **staging only**:

```bash
tl run --rm -e APP_ENV=local -e DEMO_PASSWORD='<12+ characters>' \
  -e DEMO_SEED_ON_THIS_SERVER=true -e SKIP_DISPATCH_CHECK=true migrate php artisan demo:seed --fresh
```

`--fresh` **erases the database** first.

If demo accounts were ever created on the live server, switch them all off
(suspended, sessions ended, password replaced; nothing deleted):

```bash
tl run --rm app php artisan demo:remove-accounts --dry-run   # list them
tl run --rm app php artisan demo:remove-accounts
```

## Customer sign-in needs a real SMS provider

Customers sign in with a code sent by SMS (Africa's Talking). Set
`SMS_DRIVER=africastalking` and its username and API key in `deploy/.env`.

The old "accept any code" demo mode (`OTP_DEMO_ACCEPT_ANY_CODE`) is ignored in
production on purpose: with it on, anyone who knows a customer's phone number
could sign in as that customer. Use a `local` or staging server for demos.

## Backups

Every night at 02:30 UTC `deploy/backup.sh` (cron, from the Ansible playbook)
saves the database and the stored files to `/var/backups/tastylife`, keeping
14 days. The log is
`/var/log/tastylife-backup.log`. Run one by hand any time:

```bash
/opt/tastylife/deploy/backup.sh
```

Each backup is three files with the same stamp:

| File | Holds |
|---|---|
| `tastylife-<stamp>.dump` | The database |
| `tastylife-storage-<stamp>.tar.gz` | Menu photos, driver ID documents, and the audit archive when it is kept on the server |
| `tastylife-env-<stamp>.env` | A copy of `deploy/.env`, readable by root only. It holds `APP_KEY`: without it the encrypted columns in the dump - two-factor secrets among them - cannot be read back. Keep a copy of `APP_KEY` in your password manager as well |

### Restore

Never restore over the live database while the API and workers are writing
to it. `deploy/restore.sh` does it safely (audit NF-080):

```bash
deploy/restore.sh                        # list the backups
VERIFY_ONLY=1 deploy/restore.sh latest   # restore into a side database and check it; switches nothing
deploy/restore.sh 20261202T023000Z       # the real thing
```

What it does, in order:

1. Checks the three files exist and the backup's `APP_KEY` is the one in
   `deploy/.env`. If the key differs it stops: put the backup's settings back
   first (`install -m 600 /var/backups/tastylife/tastylife-env-<stamp>.env
   deploy/.env`, then check the rest of the file is still right).
2. Restores the dump into a new database, `tastylife_restore_<stamp>`, while
   the service keeps running.
3. Verifies it: the restore finished without error, the main tables are there
   with their row counts next to the live ones, the audit log's protection is
   in place, and the newest order is shown. Up to here nothing has changed.
4. Asks you to type `SWITCH`, then stops the API, workers, scheduler and
   realtime server, renames the live database to `tastylife_before_<stamp>`
   (kept, not dropped) and the restored one to `tastylife`.
5. Saves the current files to `tastylife-storage-before-<stamp>.tar.gz` and
   puts back the backup's files.
6. Runs the migrate step (newer migrations, the app's database account),
   clears the cache, starts everything and waits for the health checks.

Then check the admin console and place a test order. Everything written after
the backup is gone from the live service, but still in
`tastylife_before_<stamp>` if something must be recovered by hand. Drop it
once you are sure:

```bash
tl exec postgres dropdb -U tastylife tastylife_before_<stamp>
```

To undo a restore: stop the services as in step 4, rename the databases back,
extract `tastylife-storage-before-<stamp>.tar.gz` into the `api-storage`
volume the same way, and start again.

When the audit archive lives in a separate bucket (`AUDIT_ARCHIVE_DISK`), it
is not in the backup and needs no restoring: it is the copy that survives.
Run `php artisan audit:verify` after a restore to check it still verifies.

Restore drills (`scripts/ops/restore-drill.sh`) restore the newest dump into
a scratch database and compare row counts, without touching anything live.

These copies sit on the same disk as the database. Every backup is also
encrypted to the team's public age key and copied to an S3-compatible bucket
when `BACKUP_AGE_RECIPIENTS` and `BACKUP_S3_*` are set; the private key that
reads them is never on the server. Setup, the monthly drill and the
lost-server runbook: [disaster recovery](../docs/ops/disaster-recovery.md).
Turn on the provider's VPS snapshots too.

A failed backup leaves `LAST_FAILURE` in the backup folder and the API raises
an alert; the next good run clears it.

## Push notifications (Kafka + Push Notification Service)

How a notification travels:

1. Something happens (order accepted, driver on the way, a new delivery offer).
2. The API's queue worker writes one message per person to the Kafka topic
   `push.notifications`. The text is already translated for each of that
   person's phones.
3. The `push-notifications` container (apps/push-notifications, Node.js) reads
   it and sends:
   - through **Firebase** for iPhones and Android phones;
   - through **Huawei Push Kit** for Huawei phones without Google services.
4. It writes each phone's outcome to `push.results`. The `push-results`
   container (`php artisan push:results`) forgets tokens that no longer work.
   Messages it cannot read go to `push.notifications.dead`.

Every sign-up and sign-in records the phone it came from (system, model,
versions, push token) in `device_tokens`.

Keys (in deploy/.env; until they are set, notifications are logged, not sent):

| Setting | Where to get it |
| --- | --- |
| `FCM_CREDENTIALS=/run/secrets/tastylife/firebase.json` | Firebase console > Project settings > Service accounts > Generate new private key. Save the file as `deploy/secrets/firebase.json` on the server (never in git). |
| `HMS_APP_ID`, `HMS_CLIENT_ID`, `HMS_CLIENT_SECRET` | AppGallery Connect > your app > App information (App ID; OAuth 2.0 client ID and secret). |

The phone apps also need their Firebase app files at build time (see
apps/customer and apps/driver READMEs, "Push notifications").

Useful commands:

```bash
# Is the push service up and reading?
docker compose -f deploy/compose.yml --env-file deploy/.env ps push-notifications push-results kafka
docker compose -f deploy/compose.yml --env-file deploy/.env logs --tail=50 push-notifications
# How far behind is it? (LAG = notifications waiting)
docker compose -f deploy/compose.yml --env-file deploy/.env exec kafka \
  /opt/kafka/bin/kafka-consumer-groups.sh --bootstrap-server localhost:9092 --describe --group push-notifications
```
