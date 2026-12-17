# Production cut-over checklist (RM-36)

How production moves from the hand-run setup it has today to the release
process staging already uses (`deploy/release.sh`: migrations first, services
replaced one at a time behind their health checks, automatic rollback). Work
through it top to bottom; every step says how to check it worked.

## Where production is today (checked 2026-12-05)

| | Production | Staging |
|---|---|---|
| Folder | `/opt/tastylife`, a plain copy of the repo from 2026-11-30 | `/opt/tastylife-staging`, a git checkout |
| Code | images `tastylife-*:prod`, built 2026-11-30 | the current `main`, `sha-<commit>` |
| Release scripts | none (`deploy/` has only `compose.yml`, `Caddyfile`, `backup.sh`) | `release.sh`, `rollback.sh`, `tl`, release history |
| Edge (Caddy) | hand-edited `Caddyfile`; no rate limits, no block list; the admin API answers on the API address (it asks for a sign-in, 401) | the repo's `Caddyfile` with all protections |
| Extra sites | tracker, coral and the staging forwarding block, edited into the `Caddyfile` | — |
| Backups | nightly at 02:30 (`/etc/cron.d/tastylife-backup`), on this server only | by hand |
| Monitoring | none | none |
| Outbox relay, Kafka | not running | running |

## A. Before the day (owner)

Nothing below can be done from the code; each needs an account, a key or a
decision.

- [ ] **SMS**: an Africa's Talking account (or the chosen provider), sender
      ID approved for the DRC; `SMS_DRIVER` and `AFRICASTALKING_*` values.
      Without them production refuses to send sign-in codes.
- [ ] **Mail**: `MAIL_*` values for a real sender (password reset, statements).
- [ ] **Fleet map**: a map provider under contract (MapTiler, Stadia or
      similar) with a key, in `FLEET_MAP_TILE_URL`, `FLEET_MAP_ATTRIBUTION` and
      Caddy's `FLEET_MAP_TILE_ORIGINS`. The default, OpenStreetMap's own tile
      server, does not allow heavy commercial use (CARTO's free maps now need
      a key too). The admin and restaurant maps use it as well, lightly.
- [ ] **Push**: the Firebase service-account file for `FCM_CREDENTIALS`
      (`deploy/secrets/`, root and group 1000, mode 640: the push service reads it).
- [ ] **Error tracking**: Sentry DSNs for the API (`SENTRY_LARAVEL_DSN`) and
      the push service (`SENTRY_DSN`); the phone apps get theirs at build
      time (`docs/ops/mobile-release.md`).
- [ ] **Payments**: provider keys, or a written decision to launch with cash
      on delivery only.
- [ ] **Off-site backups**: an S3-compatible bucket (write and list only,
      object lock on) and an age key pair; the private key stays off the
      server (`docs/ops/disaster-recovery.md`). Settings `BACKUP_S3_*`,
      `BACKUP_AGE_RECIPIENTS`.
- [ ] **Admin console**: the addresses allowed to open it, for
      `ADMIN_ALLOWED_IPS` (today it is open to everyone; `release.sh` now refuses
      a production release until it is set, or set to `0.0.0.0/0 ::/0` on purpose).
      Then the admin VPN and who gets a device on it ([admin-vpn.md](admin-vpn.md)).
- [ ] **Alerts**: where alerts go (`ALERT_*`), and a `METRICS_TOKEN`.
- [ ] **Commission**: the rate for every restaurant, set in the admin console
      (Finance > Commission, or through an accepted contract). A restaurant
      can no longer be set live without one, and the overview lists live
      restaurants that have none (QA S2: on staging every restaurant earned
      TastyLife 0 FC).
- [ ] **Refund promises**: how many days customers are told a refund takes,
      `SUPPORT_REFUND_MOBILE_MONEY_DAYS` (default 3) and
      `SUPPORT_REFUND_CASH_DAYS` (default 2), and who calls cash payers
      ([order-help.md](order-help.md#how-the-customer-gets-a-refund)).
- [ ] **First statements**: a statement settles every delivered order not
      settled before, so the first one per restaurant holds everything since
      it started and says so ("includes 412 orders from before this period").
      Generate statements weekly from the first week to keep them to a week.
- [ ] **Addresses**: keep `*.2-25-17-109.sslip.io`, or move to a real domain
      first (then change `API_HOST`, `ADMIN_HOST`, `RESTAURANT_HOST`, `FLEET_HOST`
      and rebuild the phone apps).

## B. Rehearsal on staging (done 2026-12-05)

- [x] Release from a commit with `deploy/ci-release.sh` (the same
      `release.sh` production will use).
- [x] Rollback drill: `deploy/rollback.sh` back one release and forward again,
      164 s each way, healthy throughout.
- [x] Restore drill: backup, then `VERIFY_ONLY=1 deploy/restore.sh latest`
      into a new database, all row counts equal, 7 s in total.
- [ ] One full order on staging with the TestFlight builds: sign in, order,
      restaurant accepts, driver offer push, delivery, cancel and refund
      (RM-06, RM-08).

## C. The day

Announce a short window (about 15 minutes; orders keep working for most of
it). One person runs it, one watches the health page and the apps.

1. **Back up and keep the old setup.**
   ```bash
   ssh tastylife-vps '/opt/tastylife/deploy/backup.sh && cp -a /opt/tastylife /root/tastylife-before-cutover-$(date +%Y%m%d)'
   ```
   Copy the newest `/var/backups/tastylife/tastylife-*.dump` off the server
   as well, until off-site backups run. Check: the backup log says `backup ok`.

2. **Move the extra sites out of the Caddyfile.** On the server, one file
   each in `/opt/tastylife/deploy/caddy/sites/`: `tracker.caddy`,
   `coral.caddy`, `staging.caddy`, each holding its block from today's
   `Caddyfile` unchanged (the tracker and coral containers are already on
   the `tastylife_default` network). The repository's `Caddyfile` loads them
   (`import /etc/caddy/conf.d/sites/*.caddy`) and git ignores them; CI checks
   that such a file is served (`deploy/tests/caddy-test.sh`).

3. **Bring the settings up to date.** Compare the setting names only:
   ```bash
   ssh tastylife-vps 'cd /opt/tastylife/deploy && comm -13 <(grep -oE "^[A-Z_]+=" .env | sort -u) <(grep -oE "^[A-Z_]+=" .env.example | sort -u)'
   ```
   Every name it prints is new since 2026-11-30: add it to `deploy/.env`
   with the values from part A (keep the file mode 600). Add
   `COMPOSE_PROFILES=monitoring` with the `METRICS_TOKEN` and alert receiver,
   so the release in step 5 also starts monitoring and creates its database
   account and Grafana password (`docs/ops/monitoring.md`).

4. **Copy the code** with the `rsync` command in `deploy/README.md` (it keeps
   the server-only files: `deploy/.env`, `deploy/secrets/`, `deploy/.state/`,
   `deploy/caddy/sites/`), from a clean checkout of the commit staging runs.

5. **Record today's release** so the release scripts know it, then release:
   ```bash
   ssh tastylife-vps 'cd /opt/tastylife && mkdir -p deploy/.state/production && echo prod > deploy/.state/production/current && echo "$(date -u +%FT%TZ) prod before the cut-over" >> deploy/.state/production/history'
   ssh tastylife-vps 'cd /opt/tastylife && deploy/release.sh sha-<first 12 of the commit>'
   ```
   Check: it ends with `Release ... is live`, and
   `https://api.2-25-17-109.sslip.io/api/v1/health` shows that `version`.

6. **Check the edge.** `https://api.2-25-17-109.sslip.io/api/v1/admin/dashboard`
   now answers 404 (not 401); the tracker, coral and staging addresses still
   open; the admin console opens only from the allowed addresses.

7. **Smoke test with real phones**: sign-in code arrives by SMS; a customer
   orders from a pilot restaurant; the restaurant portal shows it; a driver
   gets the offer push; delivery completes; the receipt shows the right
   total.

8. **Check monitoring** (started by the release, step 3): Grafana opens, the
   API dashboard has data, and a test alert arrives
   (`docs/ops/monitoring.md`). It needs about 700 MB more memory: check
   `free -m` afterwards, since staging runs on the same server.

9. **Turn on off-site backups**: run `deploy/backup.sh` once by hand; check
   the log says the off-site copy was written, then run the drill
   (`deploy/offsite-drill.sh`, `docs/ops/disaster-recovery.md`) and write it
   in the drill log.

## D. If it goes wrong

- **A step before 5 fails**: nothing has changed for users; stop and fix.
- **The release turns unhealthy**: `release.sh` rolls back by itself.
- **Problems after it went live** (wrong totals, a broken screen):
  `deploy/rollback.sh` goes back to the release before. The very first time,
  the release before is the 2026-11-30 setup, whose compose file is older
  than today's: go back with the copy from step 1 instead —
  ```bash
  ssh tastylife-vps 'cd /root/tastylife-before-cutover-<date> && docker compose -p tastylife --env-file deploy/.env -f deploy/compose.yml up -d --remove-orphans'
  ```
  Migrations only ever add (`docs/ops/deploys.md`), so the old code runs on
  the new database. Restore the database (`deploy/restore.sh`) only if data
  itself was damaged.

## E. The first days

- [ ] Watch the dashboards and alerts for 48 hours (RM-38); look at the
      error tracker every morning.
- [ ] Remove `/root/tastylife-before-cutover-<date>` after a week without a
      rollback.
- [ ] Monthly: the restore drill and a rollback drill, written in
      `docs/ops/disaster-recovery.md`.
