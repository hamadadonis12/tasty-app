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
| `deploy/compose.yml` | Every service: PostgreSQL, Redis, API, worker, scheduler, realtime, both portals, Caddy |
| `deploy/portal.Dockerfile` | Builds either portal (`APP=owner` or `APP=admin`) |
| `deploy/Caddyfile` | HTTPS and routing by address |
| `deploy/.env` | Secrets. **Only on the server**, readable by root only, never in git |

## Update the server with new code

From the repository root on your Mac:

```bash
rsync -az --delete \
  --exclude node_modules --exclude vendor --exclude .next --exclude .git \
  --exclude .gstack --exclude .claude --exclude .tmp-screens \
  --exclude apps/customer --exclude apps/driver --exclude apps/restaurant \
  --exclude packages/design-tokens --exclude 'apps/api/storage/logs/*' \
  --exclude 'apps/api/storage/framework/*/*' \
  --exclude apps/api/.env --exclude deploy/.env --exclude '*.tsbuildinfo' \
  ./ tastylife-vps:/opt/tastylife/

# Files on the Mac are private to your user; the containers run as another
# user and must be able to read them. (macOS rsync has no --chmod.)
ssh tastylife-vps 'cd /opt/tastylife && find . -path ./deploy/.env -prune -o -type d -exec chmod 755 {} + -o -type f -exec chmod go+r {} +'

# Build and start a named release (the previous one is kept for rollback).
ssh tastylife-vps 'cd /opt/tastylife && deploy/release.sh 2026-12-02-pr4'
```

Migrations run automatically on every update, before the API starts.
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
portal not answering. `ops:monitor` (every minute) also alerts when the worker
is stuck or the last backup failed or is more than 26 hours old.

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
cd /opt/tastylife
alias tl='docker compose -f deploy/compose.yml --env-file deploy/.env'

tl ps                      # what is running and healthy
tl logs -f app worker      # follow the API and the dispatch worker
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

Every night at 02:30 (server time) `deploy/backup.sh` saves the database and the
menu photos to `/var/backups/tastylife`, keeping 14 days. The log is
`/var/log/tastylife-backup.log`. Run one by hand any time:

```bash
/opt/tastylife/deploy/backup.sh
```

Restore the database from a dump:

```bash
tl exec -T postgres pg_restore -U tastylife -d tastylife --clean --if-exists < /var/backups/tastylife/tastylife-<stamp>.dump
```

Each backup also keeps a copy of `deploy/.env` (`tastylife-env-<stamp>.env`,
readable by root only). It holds `APP_KEY`: without it the encrypted columns in
the dump - two-factor secrets among them - cannot be read back. Keep a copy of
`APP_KEY` in your password manager as well.

These copies sit on the same disk as the database. To copy every backup off
the server, configure an rclone remote (`docker run -it --rm -v
/root/.config/rclone:/config/rclone rclone/rclone:1.68 config`) and set
`BACKUP_REMOTE=<remote>:<bucket>` in `deploy/.env`. Turn on Hostinger's VPS
snapshots too.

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
