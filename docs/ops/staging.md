# Staging (audits G-62, RM-30)

A second copy of the whole stack, on its own small server, where every change
to `main` lands by itself before anybody releases it to production. It has
its own settings, its own host names, demo data, and says **STAGING** on
every page and every API answer.

## How it differs from production

| | Production | Staging |
|---|---|---|
| Settings | `deploy/.env` (or `.env.sops`) | `deploy/.env.staging` (or `.env.staging.sops`), from `deploy/.env.staging.example` |
| Compose files | `compose.yml` + `compose.monitoring.yml` | the same + `compose.staging.yml` |
| Project / volumes | `tastylife` | `tastylife-staging` |
| `APP_ENV` | `production` | `staging` - behaves like production (two-step sign-in required for every administrator, the demo administrator included: set it up with an authenticator app at the first sign-in; no demo endpoints), but is marked |
| Data | Real | Demo restaurants, drivers, customers and orders (`demo-seed`), password `DEMO_PASSWORD` |
| SMS, email, push | Real | SMS logged, not sent (`SMS_DRIVER=log`); email sent through a staging SMTP account (`docs/ops/email.md`; with `MAIL_MAILER=log` nothing reaches anyone and the console warns; `MAIL_LOG_CHANNEL=mail` then keeps every email, links included, in `storage/logs/mail-<date>.log` for 14 days (read it with `deploy/staging.sh exec app sh -c 'tail -n 80 storage/logs/mail-*.log'`); later a test mailbox that catches every email, such as Mailpit, so staging can never email real people); no push keys |
| Sign-in codes | By SMS only | Also in the API's answer when `OTP_EXPOSE_IN_RESPONSES=true`, so a test build (`CUSTOMER_SHOW_SIMULATED_OTP=true`) can show it; production ignores the setting |
| Driver at the place | Checked | Checked, unless `DISPATCH_STAGE_LOCATION_CHECK=false` - for Driver test builds with a fixed position (`DRIVER_SIMULATE_LOCATION=true`) |
| Marking | - | Amber **STAGING** band on every portal page; `X-TastyLife-Environment: STAGING` and `X-Robots-Tag: noindex` on every answer; Sentry environment `staging` |
| Released | By hand, a tag | Automatically, every push to `main` (`.github/workflows/deploy-staging.yml`) |

Use separate secrets: a leaked staging setting must not open production.

## The staging server today: on the production VPS

Staging runs on the production server (2.25.17.109), beside production,
with nothing shared but the machine and production's Caddy:

| | |
|---|---|
| Addresses | `api.staging.2-25-17-109.sslip.io`, `restaurant.staging.2-25-17-109.sslip.io`, `admin.staging.2-25-17-109.sslip.io` (sslip.io: no DNS records needed) |
| Code | `/opt/tastylife-staging`, a git checkout at the released commit (`git log -1`); its `origin` is GitHub over https, fetched with each deploy's short-lived token |
| Settings | `/opt/tastylife-staging/deploy/.env.staging`, root only, its own secrets; no `IMAGE_PREFIX` (images are built on the server) and `COMPOSE_EXTRA_FILES=compose.shared-host.yml` |
| Stack | project `tastylife-staging`, images tagged `sha-<12>` (production's are `:prod`, which a staging release never removes), own volumes and network |
| Commands | `deploy/tl --staging ps`, `deploy/tl --staging logs -f app` (run from `/opt/tastylife-staging`) |
| Released | automatically on every push to `main` (below), by the `deploy` account, whose key can run only `deploy/ci-release.sh` |

Production's Caddy owns ports 80 and 443, so staging's Caddy does not publish
them. `deploy/compose.shared-host.yml` (on the server) publishes it on the
Docker bridge only, `172.18.0.1:8081`, with `deploy/Caddyfile.shared-host`: the
repository's Caddyfile with `auto_https off`, `http_port 8081`, `http://` site
addresses and production's Caddy as a trusted proxy. Production's Caddyfile
(`/opt/tastylife/deploy/Caddyfile`) passes the staging addresses to it (api,
admin, restaurant and, since 18 Dec 2026, fleet), between
`# BEGIN tastylife-staging` and `# END tastylife-staging`, and gets their
certificates. A new staging address must be added to that list too, or it
fails with a TLS error; that file is production's, so back it up, `caddy
validate`, and `caddy reload` (never restart) in `tastylife-caddy-1`.

`deploy/compose.shared-host.yml` and `deploy/Caddyfile.shared-host` exist on
the server only (untracked in the checkout, so a release leaves them alone).
When the repository's Caddyfile changes, bring the change into
`Caddyfile.shared-host` by hand.

Its `trusted_proxies` must name production's Caddy only, never a whole private
range: any address listed there may choose the visitor address Caddy sees.
Production's Caddy reaches `172.18.0.1:8081` through Docker's port forwarder,
so staging's Caddy sees it come from the gateway of staging's own network:
`trusted_proxies static 172.19.0.1/32` (set 18 Dec 2026; check with
`docker exec tastylife-staging-caddy-1 netstat -tn`, and after a change that
the `client_ip` in its log is still each visitor's public address).
The admin console's address check and the blocked-address list use that
visitor address (`client_ip`, security review 13 Dec 2026). A
`Caddyfile.shared-host` copied before that change still has `remote_ip`,
which there is production Caddy's address for everybody: replace both
`remote_ip` matchers with `client_ip` when bringing the change over, and set
`ADMIN_ALLOWED_IPS` in `.env.staging` (empty opens the staging console to
every address).

The automatic deploy builds on the server, so GitHub publishes no images for
it: the repository variable `STAGING_BUILDS_ON_SERVER` is `true`, beside the
secrets and variables listed under "Setting it up". A release is the same
health-gated, self-rolling-back `deploy/release.sh` as production, built one
image at a time so production keeps its memory.

To release a commit by hand (GitHub Actions not running, say): push it to the
server's checkout, then start the same script the deploy key runs:

```bash
git push root@2.25.17.109:/opt/tastylife-staging <commit>:refs/heads/manual
ssh root@2.25.17.109 '/opt/tastylife-staging/deploy/ci-release.sh <full commit id> < /dev/null'
```

Production's Caddyfile on the server is edited by hand (tracker, coral and
staging blocks). A production release that replaces it from the repository
would drop those addresses: carry the blocks over first.

## Setting it up (once)

1. A VPS (2 GB is enough) and three DNS names, e.g. `api.staging.<domain>`,
   `restaurant.staging.<domain>`, `admin.staging.<domain>`.
2. In `deploy/ansible/inventory.yml`, the server under `staging`, with
   `tastylife_ci_deploy_key` set to the public half of a new key made for CI:
   `ssh-keygen -t ed25519 -f staging-ci -C staging-ci -N ''`.
   Run the playbook ([server-setup.md](server-setup.md)).
3. On the server, a checkout the deploy script can update:

   ```bash
   sudo git clone <repository URL> /opt/tastylife     # with a read-only deploy key
   sudo cp /opt/tastylife/deploy/.env.staging.example /opt/tastylife/deploy/.env.staging
   sudo chmod 600 /opt/tastylife/deploy/.env.staging   # then fill it in
   ```

   The repository is private: add a **read-only deploy key** for the server
   in GitHub (Settings > Deploy keys) and configure it for root.
4. In GitHub (Settings > Environments > `staging`): set **Deployment
   branches** to `main` only, then add as **environment** secrets (not
   repository secrets, which every branch's workflow can read):
   - `STAGING_SSH_HOST`, `STAGING_SSH_KEY` (the private half of
     `staging-ci`), `STAGING_SSH_KNOWN_HOSTS` (`ssh-keyscan <host>`);
   and in Settings > Secrets and variables > Actions:
   - variables `STAGING_API_URL` (`https://api.staging.<domain>/api/v1`) and
     `STAGING_URL` (the restaurant portal's address, shown on the deploy).
5. Push to `main`, or run "Deploy staging" by hand.

The server side refuses any commit that is not on `main` as well
(`deploy/ci-release.sh`, tested by `deploy/tests/ci-release-test.sh`): the
key can reach a server that also runs production.

Until the three secrets exist, the workflow finishes green with a notice
saying staging is not set up.

## What a staging deploy does

1. `images.yml` publishes the commit's images as `sha-<12>` to GitHub's
   registry - unless `STAGING_BUILDS_ON_SERVER` is `true`, when the server
   builds them in step 2 instead.
2. The workflow connects as `deploy@staging`. That key can run exactly one
   thing, `deploy/ci-release.sh <commit>`: it logs in to the registry with
   the job's short-lived token, moves the checkout to the commit, and runs
   `TASTYLIFE_ENV=staging deploy/release.sh sha-<12>` - the same
   health-gated, self-rolling-back release as production
   ([deploys.md](deploys.md)), plus the demo seeder.
3. The workflow waits until staging's `/health` reports the new version.

## Demo data

The seeder runs after every staging release and updates the demo records in
place. To start again from nothing, set `STAGING_RESEED=fresh` in
`deploy/.env.staging`, release once, then empty it again. Demo accounts and
the shared password are listed in `docs/demo/`.

## Testing the phone apps against staging

```bash
flutter run --release --dart-define=API_BASE_URL=https://api.staging.<domain>/api/v1 \
  --dart-define=APP_ENVIRONMENT=staging
```
