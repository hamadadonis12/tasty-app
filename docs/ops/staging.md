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
| `APP_ENV` | `production` | `staging` - behaves like production (two-step sign-in required, no demo endpoints), but is marked |
| Data | Real | Demo restaurants, drivers, customers and orders (`demo-seed`), password `DEMO_PASSWORD` |
| SMS, email, push | Real | Logged, not sent (`SMS_DRIVER=log`, `MAIL_MAILER=log`, no push keys) |
| Marking | - | Amber **STAGING** band on every portal page; `X-TastyLife-Environment: STAGING` and `X-Robots-Tag: noindex` on every answer; Sentry environment `staging` |
| Released | By hand, a tag | Automatically, every push to `main` (`.github/workflows/deploy-staging.yml`) |

Use separate secrets: a leaked staging setting must not open production.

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
4. In GitHub (Settings > Secrets and variables > Actions):
   - secrets `STAGING_SSH_HOST`, `STAGING_SSH_KEY` (the private half of
     `staging-ci`), `STAGING_SSH_KNOWN_HOSTS` (`ssh-keyscan <host>`);
   - variables `STAGING_API_URL` (`https://api.staging.<domain>/api/v1`) and
     `STAGING_URL` (the restaurant portal's address, shown on the deploy).
5. Push to `main`, or run "Deploy staging" by hand.

Until the three secrets exist, the workflow finishes green with a notice
saying staging is not set up.

## What a staging deploy does

1. `images.yml` publishes the commit's images as `sha-<12>` to GitHub's
   registry.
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
